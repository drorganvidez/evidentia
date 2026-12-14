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
use Throwable;
use Tests\TestCase;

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
        $pattern = '/<<(?P<dict>(?:(?!<<|>>).|<<.*?>>)*?\/Subtype\s*\/Image(?:(?!<<|>>).|<<.*?>>)*?)>>\s*stream\r?\n(?P<stream>.*?)\r?\nendstream/s';

        if (! preg_match_all($pattern, $pdf, $matches, PREG_SET_ORDER)) {
            return [];
        }

        foreach ($matches as $match) {
            $dict = $match['dict'];
            if (! preg_match('/\/Width\s+(\d+)/', $dict, $w) || ! preg_match('/\/Height\s+(\d+)/', $dict, $h)) {
                continue;
            }
            $width = (int) $w[1];
            $height = (int) $h[1];

            $raw = str_contains($dict, '/FlateDecode') ? @gzuncompress($match['stream']) : $match['stream'];
            if (! is_string($raw) || $raw === '') {
                continue;
            }

            $png = $this->pdfImageToPng($dict, $raw, $width, $height);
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

    private function pdfImageToPng(string $dict, string $raw, int $width, int $height): ?string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            return null;
        }

        if (preg_match('/\/ColorSpace\s*\[\s*\/Indexed\s*\/DeviceRGB\s+\d+\s*<([0-9A-Fa-f\s]+)>\s*\]/', $dict, $pal)) {
            $paletteBytes = hex2bin(preg_replace('/\s+/', '', $pal[1]));
            if ($paletteBytes === false) {
                imagedestroy($image);

                return null;
            }
            $bits = preg_match('/\/BitsPerComponent\s+(\d+)/', $dict, $b) ? (int) $b[1] : 8;
            $rowBytes = (int) ceil(($width * $bits) / 8);

            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $byteIndex = $y * $rowBytes + intdiv($x * $bits, 8);
                    if (! isset($raw[$byteIndex])) {
                        continue;
                    }
                    $byte = ord($raw[$byteIndex]);
                    $shift = 8 - $bits - (($x * $bits) % 8);
                    $idx = ($byte >> $shift) & ((1 << $bits) - 1);
                    $offset = $idx * 3;
                    $r = ord($paletteBytes[$offset] ?? "\xFF");
                    $g = ord($paletteBytes[$offset + 1] ?? "\xFF");
                    $bVal = ord($paletteBytes[$offset + 2] ?? "\xFF");
                    imagesetpixel($image, $x, $y, imagecolorallocate($image, $r, $g, $bVal));
                }
            }
        } elseif (str_contains($dict, '/DeviceRGB')) {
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

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::where('rol', $role)->first() ?? Role::forceCreate(['rol' => $role, 'slug' => strtolower($role)]));

        return $user;
    }
}
