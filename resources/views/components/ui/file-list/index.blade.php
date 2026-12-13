{{--
    Attached files: an icon by type, the name, a readable size, a button that shows it in a modal when the browser can
    (preview: a PDF in a frame, an image as it is, with a link to open it in a new tab) and a download button; an
    empty state without files.
    <x-ui.file-list :files="[['name' => 'informe-final.pdf', 'size' => 1258291, 'href' => '/files/1', 'type' => 'application/pdf']]" />
    <x-ui.file-list :files="$proofs" label="Pruebas de la evidencia" empty-text="No hay pruebas adjuntas" />
    A file is ['name', 'size' => bytes or null, 'href' => null, 'preview' => url or null, 'type' => mime type or
    extension, or null]. The
    controller builds them, for instance $proofs = $evidence->proofs->map(fn ($proof) => ['name' => $proof->file->name,
    'size' => $proof->file->size, 'href' => route('proof.download', $proof->id), 'type' => $proof->file->type]).
    files takes an array or a collection; an Arrayable item (a model) is read through toArray().
    <x-ui.file-list :files="$proofs" label="Pruebas de la evidencia" grouped />
    grouped splits the files by kind (App\Enums\ProofKind: images, documents, spreadsheets...), each kind under an h3
    with its count, once there are more than four files of more than one kind; fewer files stay one list.
    Each file is drawn by x-ui.file-list.item.
--}}
@use('Illuminate\Contracts\Support\Arrayable')
@use('App\Enums\ProofKind')
@props([
    'files' => [],
    'emptyText' => 'No hay pruebas adjuntas',
    'downloadLabel' => 'Descargar',
    'previewLabel' => 'Ver',
    'label' => 'Archivos adjuntos',
    'grouped' => false,
])
@php
    $files = collect($files)->map(fn($file) => $file instanceof Arrayable ? $file->toArray() : $file)->values()->all();
    $groups = [];
    // a few files read better as one list: they are grouped from five on, and only when they are of several kinds
    if ($grouped && count($files) > 4) {
        $byKind = collect($files)->groupBy(function (array $file) {
            $type = (string) ($file['type'] ?? '');

            return ProofKind::fromExtension(
                $type !== '' && !str_contains($type, '/')
                    ? $type
                    : pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION),
            )->value;
        });
        if ($byKind->count() > 1) {
            $groups = collect(ProofKind::cases())
                ->filter(fn(ProofKind $kind) => $byKind->has($kind->value))
                ->map(fn(ProofKind $kind) => ['kind' => $kind, 'files' => $byKind[$kind->value]->all()])
                ->values()
                ->all();
        }
    }
    $groupId = 'files-' . substr(md5($label), 0, 6);
@endphp
@if ($files === [])
    <x-ui.empty icon="paperclip" :title="$emptyText" size="sm" :level="3" {{ $attributes }} />
@elseif ($groups === [])
    <ul aria-label="{{ $label }}" {{ $attributes->class(['grid gap-2']) }}>
        @foreach ($files as $file)
            <x-ui.file-list.item :file="$file" :download-label="$downloadLabel" :preview-label="$previewLabel" />
        @endforeach
    </ul>
@else
    <div {{ $attributes->class(['grid gap-5']) }} data-file-groups>
        @foreach ($groups as $group)
            @php($headingId = $groupId . '-' . $group['kind']->value)
            <section aria-labelledby="{{ $headingId }}" class="grid min-w-0 gap-2"
                data-file-group="{{ $group['kind']->value }}">
                <h3 id="{{ $headingId }}" class="flex items-center gap-2 text-sm font-semibold text-ink-muted">
                    <x-ui.icon :name="$group['kind']->icon()" class="size-4" />
                    {{ $group['kind']->plural() }}
                    <x-ui.badge variant="count">{{ count($group['files']) }}</x-ui.badge>
                </h3>
                <ul aria-label="{{ $group['kind']->plural() }} · {{ $label }}" class="grid gap-2">
                    @foreach ($group['files'] as $file)
                        <x-ui.file-list.item :file="$file" :download-label="$downloadLabel" :preview-label="$previewLabel" />
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
@endif
