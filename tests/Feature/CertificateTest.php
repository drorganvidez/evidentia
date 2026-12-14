<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Attendee;
use App\Models\Certificate;
use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Support\CertificatePdf;
use chillerlan\QRCode\QRCode as QrReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Throwable;

class CertificateTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_student_downloads_the_same_certificate_of_an_attended_event(): void
    {
        $student = $this->user('STUDENT', ['name' => 'Lucía', 'surname' => 'Pérez Romero']);
        $event = Event::forceCreate(['name' => 'Taller de <b>Git</b>', 'hours' => 1.5, 'start_datetime' => '2026-10-20 09:00']);
        Attendee::forceCreate(['event_id' => $event->id, 'user_id' => $student->id, 'status' => Attendee::ATTENDED]);

        $this->actingAs($student)->get(route('attendee.list'))
            ->assertSee(route('certificate.attendance', $event->id));

        $response = $this->get(route('certificate.attendance', $event->id))->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $certificate = Certificate::sole();
        $this->assertSame(Certificate::ATTENDANCE, $certificate->type);
        $this->assertSame('Lucía Pérez Romero', $certificate->recipient_name);
        $this->assertSame('Taller de Git', $certificate->title);
        $this->assertSame(1.5, $certificate->hours);
        $this->assertMatchesRegularExpression('/^[2-9A-Z]{4}-[2-9A-Z]{4}-[2-9A-Z]{4}$/', $certificate->code);

        $this->get(route('certificate.attendance', $event->id))->assertOk();
        $this->assertSame(1, Certificate::count());
    }

    public function test_no_certificate_without_a_confirmed_attendance(): void
    {
        $student = $this->user('STUDENT');
        $event = Event::forceCreate(['name' => 'Charla', 'hours' => 1]);
        Attendee::forceCreate(['event_id' => $event->id, 'user_id' => $student->id, 'status' => 'Attending']);

        $this->actingAs($student)->get(route('certificate.attendance', $event->id))->assertNotFound();
        $this->assertSame(0, Certificate::count());
    }

    public function test_the_management_issues_a_diploma_that_the_recipient_downloads(): void
    {
        $president = $this->user('PRESIDENT');
        $student = $this->user('STUDENT', ['name' => 'Juan', 'surname' => 'García López']);

        $this->actingAs($president)->post(route('certificate.store'), ['title' => '', 'issued_at' => ''])
            ->assertSessionHasErrors(['title', 'issued_at', 'recipient_name']);

        $this->post(route('certificate.store'), [
            'user_id' => $student->id, 'title' => 'ganar el concurso de carteles', 'hours' => 2, 'issued_at' => '2026-11-07',
        ])->assertRedirect(route('certificate.index'));

        $diploma = Certificate::sole();
        $this->assertSame(Certificate::DIPLOMA, $diploma->type);
        $this->assertSame('Juan García López', $diploma->recipient_name);
        $this->assertSame($president->id, $diploma->issued_by);
        $this->assertTrue(ActivityLog::where('action', 'certificate.issued')->exists());

        $this->get(route('certificate.index'))->assertOk()->assertSee($diploma->code);

        $this->actingAs($student)->get(route('attendee.list'))->assertSee('ganar el concurso de carteles');
        $this->get(route('certificate.download', $diploma->code))->assertOk();
        $this->actingAs($this->user('STUDENT'))->get(route('certificate.download', $diploma->code))->assertNotFound();
    }

    public function test_a_diploma_for_somebody_outside_the_platform(): void
    {
        $this->actingAs($this->user('LECTURE'))->post(route('certificate.store'), [
            'recipient_name' => 'Ada Ponente', 'title' => 'impartir la charla de apertura', 'issued_at' => '2026-11-07',
        ])->assertRedirect();

        $this->assertNull(Certificate::sole()->user_id);
        $this->assertSame('Ada Ponente', Certificate::sole()->recipient_name);
    }

    public function test_only_the_management_lists_and_issues_diplomas(): void
    {
        $this->actingAs($this->user('STUDENT'));
        $this->get(route('certificate.index'))->assertNotFound();
        $this->post(route('certificate.store'), ['recipient_name' => 'X', 'title' => 'Y', 'issued_at' => '2026-11-07']);
        $this->assertSame(0, Certificate::count());
    }

    public function test_anybody_verifies_a_code_and_a_revoked_one_stops_being_valid(): void
    {
        $diploma = Certificate::create(['type' => Certificate::DIPLOMA, 'recipient_name' => 'Ada Ponente', 'title' => 'la charla de apertura']);

        $this->get(route('certificate.verify', strtolower($diploma->code)))
            ->assertOk()->assertSee('Certificado válido')->assertSee('Ada Ponente');
        $this->get(route('certificate.verify', ['code' => 'AAAA-BBBB-CCCC']))->assertOk()->assertSee('Código no válido');

        $this->actingAs($this->user('PRESIDENT'))->delete(route('certificate.destroy', $diploma->id))
            ->assertRedirect(route('certificate.index'));
        $this->assertTrue(ActivityLog::where('action', 'certificate.revoked')->exists());

        auth()->logout();
        $this->get(route('certificate.verify', $diploma->code))->assertSee('Código no válido');
    }

    public function test_certificate_and_diploma_pdfs_embed_a_scannable_qr_with_the_verification_url(): void
    {
        $student = $this->user('STUDENT', ['name' => 'Lucía', 'surname' => 'Pérez Romero']);
        $event = Event::forceCreate(['name' => 'Taller de Git', 'hours' => 1.5, 'start_datetime' => '2026-10-20 09:00']);

        $attendance = Certificate::create([
            'type' => Certificate::ATTENDANCE,
            'user_id' => $student->id,
            'event_id' => $event->id,
            'recipient_name' => 'Lucía Pérez Romero',
            'title' => 'Taller de Git',
            'hours' => 1.5,
        ]);

        $diploma = Certificate::create([
            'type' => Certificate::DIPLOMA,
            'recipient_name' => 'Ada Ponente',
            'title' => 'impartir la charla de apertura',
            'hours' => 2,
        ]);

        foreach ([$attendance, $diploma] as $certificate) {
            $html = view('certificate.pdf', ['certificate' => $certificate])->render();

            $this->assertStringContainsString('class="certificate-qr"', $html);
            $this->assertStringNotContainsString('src="http', $html, 'The QR must be generated on the server without external services');

            $pdf = CertificatePdf::render($certificate);

            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertContains(
                $certificate->verifyUrl(),
                $this->extractQrPayloadsFromPdf($pdf),
                'The rendered PDF must contain a scannable QR pointing to '.$certificate->verifyUrl(),
            );
        }
    }

    /**
     * Extracts every embedded PDF image XObject, reconstructs it as PNG via GD and returns all decoded QR payloads.
     *
     * @return list<string>
     */
    private function extractQrPayloadsFromPdf(string $pdf): array
    {
        $payloads = [];
        $offset = 0;

        while (($pos = strpos($pdf, '/Subtype /Image', $offset)) !== false) {
            $offset = $pos + 15;

            $objStart = strrpos(substr($pdf, 0, $pos), ' obj');
            if ($objStart === false) {
                continue;
            }
            $dictStart = strpos($pdf, '<<', $objStart);
            $streamMarker = strpos($pdf, 'stream', $pos);
            if ($dictStart === false || $streamMarker === false) {
                continue;
            }

            $dict = substr($pdf, $dictStart, $streamMarker - $dictStart);
            if (! preg_match('/\/Width\s+(\d+)/', $dict, $w) || ! preg_match('/\/Height\s+(\d+)/', $dict, $h)) {
                continue;
            }

            $streamStart = $streamMarker + 6;
            if (substr($pdf, $streamStart, 2) === "\r\n") {
                $streamStart += 2;
            } elseif (($pdf[$streamStart] ?? '') === "\n") {
                $streamStart += 1;
            }

            if (preg_match('/\/Length\s+(\d+)/', $dict, $len)) {
                $stream = substr($pdf, $streamStart, (int) $len[1]);
            } else {
                $streamEnd = strpos($pdf, 'endstream', $streamStart);
                if ($streamEnd === false) {
                    continue;
                }
                $stream = rtrim(substr($pdf, $streamStart, $streamEnd - $streamStart), "\r\n");
            }

            $png = $this->pdfImageToPng($dict, $stream, (int) $w[1], (int) $h[1]);
            if ($png === null) {
                continue;
            }

            try {
                $payloads[] = (string) (new QrReader)->readFromBlob($png);
            } catch (Throwable) {
                // Other embedded images (such as the Evidentia brand mark) are not QR codes
            }
        }

        return $payloads;
    }

    private function pdfImageToPng(string $dict, string $stream, int $width, int $height): ?string
    {
        // Dompdf stores PNGs with FlateDecode + PNG Predictor 15: the compressed stream is directly a valid PNG IDAT payload
        if (str_contains($dict, '/FlateDecode') && preg_match('/\/Predictor\s+1[0-5]/', $dict)) {
            $colors = preg_match('/\/Colors\s+(\d+)/', $dict, $c) ? (int) $c[1] : (str_contains($dict, '/DeviceGray') ? 1 : 3);
            $colorType = $colors === 1 ? 0 : 2;
            $bits = preg_match('/\/BitsPerComponent\s+(\d+)/', $dict, $b) ? (int) $b[1] : 8;
            $ihdr = pack('NNCCCCC', $width, $height, $bits, $colorType, 0, 0, 0);

            return "\x89PNG\r\n\x1a\n"
                .$this->pngChunk('IHDR', $ihdr)
                .$this->pngChunk('IDAT', $stream)
                .$this->pngChunk('IEND', '');
        }

        $raw = str_contains($dict, '/FlateDecode') ? @gzuncompress($stream) : $stream;
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            return null;
        }

        if (str_contains($dict, '/DeviceRGB')) {
            $pos = 0;
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $r = ord($raw[$pos++] ?? "\xFF");
                    $g = ord($raw[$pos++] ?? "\xFF");
                    $bVal = ord($raw[$pos++] ?? "\xFF");
                    imagesetpixel($image, $x, $y, imagecolorallocate($image, $r, $g, $bVal));
                }
            }
        } elseif (str_contains($dict, '/DeviceGray')) {
            $pos = 0;
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $v = ord($raw[$pos++] ?? "\xFF");
                    imagesetpixel($image, $x, $y, imagecolorallocate($image, $v, $v, $v));
                }
            }
        } else {
            imagedestroy($image);

            return null;
        }

        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);

        return is_string($png) ? $png : null;
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::where('rol', $role)->first() ?? Role::forceCreate(['rol' => $role, 'slug' => strtolower($role)]));

        return $user;
    }
}
