<?php

namespace App\Enums;

/**
 * Kind of a proof, read from the extension of its file: what Mis pruebas filters by and what the view of an evidence
 * groups its proofs by. A file of an extension not listed here is Other.
 */
enum ProofKind: string
{
    case Image = 'image';
    case Document = 'document';
    case Spreadsheet = 'spreadsheet';
    case Presentation = 'presentation';
    case Archive = 'archive';
    case Other = 'other';

    private const EXTENSIONS = [
        'image' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'bmp', 'heic', 'heif', 'tif', 'tiff'],
        'document' => ['pdf', 'doc', 'docx', 'odt', 'rtf', 'txt', 'md'],
        'spreadsheet' => ['xls', 'xlsx', 'ods', 'csv'],
        'presentation' => ['ppt', 'pptx', 'odp', 'key'],
        'archive' => ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz'],
    ];

    public static function fromExtension(?string $extension): self
    {
        $extension = strtolower((string) $extension);
        foreach (self::EXTENSIONS as $kind => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return self::from($kind);
            }
        }

        return self::Other;
    }

    /** Extensions of this kind, in lower case; Other has none of its own (it is every extension not listed). */
    public function extensions(): array
    {
        return self::EXTENSIONS[$this->value] ?? [];
    }

    /** Every listed extension, the ones Other leaves out. */
    public static function knownExtensions(): array
    {
        return array_merge(...array_values(self::EXTENSIONS));
    }

    public function label(): string
    {
        return match ($this) {
            self::Image => 'Imagen',
            self::Document => 'Documento',
            self::Spreadsheet => 'Hoja de cálculo',
            self::Presentation => 'Presentación',
            self::Archive => 'Comprimido',
            self::Other => 'Otro',
        };
    }
}
