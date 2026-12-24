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

    /** Value of the tipo filter in the URL of Mis pruebas. */
    public function slug(): string
    {
        return match ($this) {
            self::Image => 'imagenes',
            self::Document => 'documentos',
            self::Spreadsheet => 'hojas',
            self::Presentation => 'presentaciones',
            self::Archive => 'comprimidos',
            self::Other => 'otros',
        };
    }

    public static function fromSlug(?string $slug): ?self
    {
        foreach (self::cases() as $kind) {
            if ($kind->slug() === $slug) {
                return $kind;
            }
        }

        return null;
    }

    /** Plural label, for the tabs and the groups of proofs. */
    public function plural(): string
    {
        return match ($this) {
            self::Image => 'Imágenes',
            self::Document => 'Documentos',
            self::Spreadsheet => 'Hojas de cálculo',
            self::Presentation => 'Presentaciones',
            self::Archive => 'Comprimidos',
            self::Other => 'Otros',
        };
    }

    /** Lucide icon of the kind. */
    public function icon(): string
    {
        return match ($this) {
            self::Image => 'image',
            self::Document => 'file-text',
            self::Spreadsheet => 'file-spreadsheet',
            self::Presentation => 'presentation',
            self::Archive => 'file-archive',
            self::Other => 'file',
        };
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
