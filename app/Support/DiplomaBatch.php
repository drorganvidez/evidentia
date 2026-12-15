<?php

namespace App\Support;

use App\Imports\DiplomasImport;
use App\Models\Certificate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Parses a spreadsheet of diplomas into preview rows (matched account, free name or error) and builds the ZIP
 * archive containing every rendered PDF of an emitted batch.
 */
final class DiplomaBatch
{
    public const STATUS_MATCHED = 'matched';

    public const STATUS_FREE = 'free';

    public const STATUS_ERROR = 'error';

    /**
     * Reads the first sheet of an uploaded spreadsheet (.xlsx, .xls or .csv) and returns the parsed preview.
     *
     * @return array{rows: list<array<string, mixed>>, counts: array{total: int, valid: int, matched: int, free: int, error: int}}
     */
    public static function parseFile(string $path): array
    {
        $rows = Excel::toArray(new DiplomasImport, $path)[0] ?? [];

        return self::parseRows($rows);
    }

    /**
     * Normalises, matches and validates every non-empty row of the spreadsheet.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, counts: array{total: int, valid: int, matched: int, free: int, error: int}}
     */
    public static function parseRows(array $rows): array
    {
        $users = User::query()->select(['id', 'username', 'email', 'name', 'surname'])->get();
        $byUsername = [];
        $byEmail = [];
        foreach ($users as $user) {
            if (filled($user->username)) {
                $byUsername[mb_strtolower(trim((string) $user->username))] = $user;
            }
            if (filled($user->email)) {
                $byEmail[mb_strtolower(trim((string) $user->email))] = $user;
            }
        }

        $parsed = [];
        $counts = ['total' => 0, 'valid' => 0, 'matched' => 0, 'free' => 0, 'error' => 0];

        foreach ($rows as $index => $raw) {
            $uvus = self::cell($raw, ['uvus', 'username']);
            $email = self::cell($raw, ['correo', 'email']);
            $name = self::cell($raw, ['nombre', 'recipient_name']);
            $title = self::cell($raw, ['motivo', 'title']);
            $body = self::cell($raw, ['texto', 'body']);
            $hoursRaw = $raw['horas'] ?? $raw['hours'] ?? null;
            $dateRaw = $raw['fecha'] ?? $raw['issued_at'] ?? null;

            $hoursString = is_scalar($hoursRaw) ? trim((string) $hoursRaw) : '';
            $dateString = is_scalar($dateRaw) ? trim((string) $dateRaw) : '';

            if ($uvus === '' && $email === '' && $name === '' && $title === '' && $body === '' && $hoursString === '' && $dateString === '') {
                continue;
            }

            $errors = [];
            $user = null;
            $hasAccountLookup = $uvus !== '' || $email !== '';

            if ($hasAccountLookup) {
                if ($uvus !== '') {
                    $user = $byUsername[mb_strtolower($uvus)] ?? null;
                }
                if ($user === null && $email !== '') {
                    $user = $byEmail[mb_strtolower($email)] ?? null;
                }
                if ($user === null) {
                    $errors[] = 'No existe ninguna cuenta con ese UVUS o correo.';
                }
            }

            $recipientName = $name !== ''
                ? $name
                : ($user !== null ? trim($user->name.' '.$user->surname) : '');

            if ($recipientName === '' && ! $hasAccountLookup) {
                $errors[] = 'Falta indicar uvus, correo o nombre.';
            } elseif (mb_strlen($recipientName) > 255) {
                $errors[] = 'El nombre supera los 255 caracteres.';
            }

            if ($title === '') {
                $errors[] = 'Falta el motivo.';
            } elseif (mb_strlen($title) > 255) {
                $errors[] = 'El motivo supera los 255 caracteres.';
            }

            if ($body !== '' && mb_strlen($body) > 2000) {
                $errors[] = 'El texto supera los 2000 caracteres.';
            }

            $hours = null;
            if ($hoursString !== '') {
                $normalisedHours = str_replace(',', '.', $hoursString);
                if (! is_numeric($normalisedHours)) {
                    $errors[] = 'Las horas deben ser un número válido.';
                } else {
                    $hours = (float) $normalisedHours;
                    if ($hours < 0 || $hours > 999) {
                        $errors[] = 'Las horas deben estar entre 0 y 999.';
                    }
                }
            }

            $issuedAt = self::parseDate($dateRaw);
            if ($issuedAt === null) {
                $errors[] = $dateString === ''
                    ? 'Falta la fecha.'
                    : 'La fecha no es válida (usa AAAA-MM-DD o DD/MM/AAAA).';
            }

            if ($errors !== []) {
                $status = self::STATUS_ERROR;
                $counts['error']++;
            } elseif ($user !== null) {
                $status = self::STATUS_MATCHED;
                $counts['matched']++;
                $counts['valid']++;
            } else {
                $status = self::STATUS_FREE;
                $counts['free']++;
                $counts['valid']++;
            }

            $counts['total']++;
            $parsed[] = [
                'line' => $index + 2,
                'status' => $status,
                'user_id' => $user?->id,
                'user_label' => $user !== null ? trim($user->name.' '.$user->surname).' ('.$user->username.')' : null,
                'uvus' => $uvus,
                'email' => $email,
                'recipient_name' => $recipientName,
                'title' => $title,
                'body' => $body !== '' ? $body : null,
                'hours' => $hours,
                'issued_at' => $issuedAt,
                'errors' => $errors,
            ];
        }

        return ['rows' => $parsed, 'counts' => $counts];
    }

    /**
     * Builds a temporary ZIP file containing one rendered PDF per certificate and returns its path.
     *
     * @param  Collection<int, Certificate>|list<Certificate>  $certificates
     */
    public static function buildZip(Collection|array $certificates): string
    {
        $path = tempnam(sys_get_temp_dir(), 'diplomas');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo preparar el archivo ZIP de diplomas.');
        }

        foreach ($certificates as $certificate) {
            $zip->addFromString($certificate->fileName(), CertificatePdf::render($certificate));
        }

        $zip->close();

        return $path;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     */
    private static function cell(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && is_scalar($row[$key])) {
                $value = trim((string) $row[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    private static function parseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            try {
                return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('Y-m-d');
            } catch (Throwable) {
                return null;
            }
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);
        if ($text === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $text);
                if ($date !== false && $date->format($format) === $text) {
                    return $date->format('Y-m-d');
                }
            } catch (Throwable) {
                // try next format
            }
        }

        return null;
    }
}
