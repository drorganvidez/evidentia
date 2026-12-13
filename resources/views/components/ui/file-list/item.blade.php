{{--
    One file of x-ui.file-list: an icon by type, the name, a readable size, a button that shows it in a modal when the
    browser can (a PDF in a frame, an image as it is, with a link to open it in a new tab) and a download button.
    <x-ui.file-list.item :file="['name' => 'acta.pdf', 'size' => 1024, 'href' => '/files/1', 'type' => 'pdf']" />
--}}
@props([
    'file' => [],
    'downloadLabel' => 'Descargar',
    'previewLabel' => 'Ver',
])
@php
    $iconFor = function (string $name, ?string $type): string {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = strtolower((string) $type);
        $images = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'avif', 'heic', 'bmp'];
        $archives = ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2'];

        return match (true) {
            str_starts_with($type, 'image/'),
            in_array($extension, $images, true),
            in_array($type, $images, true)
                => 'image',
            in_array($extension, $archives, true),
            in_array($type, $archives, true),
            str_contains($type, 'zip'),
            str_contains($type, 'compressed'),
            str_contains($type, 'x-tar')
                => 'file-archive',
            default => 'file-text',
        };
    };
    $name = (string) ($file['name'] ?? '');
    $size = \App\Models\File::humanSize($file['size'] ?? null);
    $href = $file['href'] ?? null;
    $preview = $file['preview'] ?? null;
@endphp
<li class="glass-2 flex min-w-0 items-center gap-3 rounded-lg px-4 py-3 text-md">
    <x-ui.icon :name="$iconFor($name, $file['type'] ?? null)" class="size-5 text-ink-muted" />
    <span class="min-w-0 flex-1 truncate" title="{{ $name }}">{{ $name }}</span>
    @if ($size !== null)
        <span class="font-mono text-sm whitespace-nowrap text-ink-muted tabular-nums">{{ $size }}</span>
    @endif
    @if ($preview !== null)
        @php
            $previewId = 'preview-' . substr(md5($preview), 0, 12);
            $type = Str::lower((string) ($file['type'] ?? ''));
            $isPdf = in_array($type, ['pdf', 'application/pdf'], true) || Str::endsWith(Str::lower($name), '.pdf');
        @endphp
        <x-ui.dialog :id="$previewId" :title="$name" size="xl" data-preview>
            <x-slot:trigger>
                <x-ui.button icon-only icon="eye" :label="$previewLabel . ' ' . $name" variant="ghost" size="sm"
                    aria-haspopup="dialog" aria-controls="{{ $previewId }}" x-on:click="show" />
            </x-slot:trigger>
            {{-- Lazy: the frame or the image loads when the modal opens, not with the page --}}
            @if ($isPdf)
                <iframe src="{{ $preview }}" title="{{ $name }}" loading="lazy"
                    class="block h-[70dvh] w-full rounded-lg border border-rule bg-white"></iframe>
            @else
                <img src="{{ $preview }}" alt="{{ $name }}" loading="lazy"
                    class="mx-auto block h-auto max-h-[70dvh] w-auto max-w-full rounded-lg">
            @endif
            <x-slot:footer>
                <x-ui.button :href="$preview" target="_blank" rel="noopener" icon="external-link" variant="quiet">Abrir
                    en otra pestaña</x-ui.button>
                @if ($href !== null)
                    <x-ui.button :href="$href" icon="download">{{ $downloadLabel }}</x-ui.button>
                @endif
            </x-slot:footer>
        </x-ui.dialog>
    @endif
    @if ($href !== null)
        <x-ui.button icon-only icon="download" :label="$downloadLabel . ' ' . $name" :href="$href" variant="ghost" size="sm" />
    @endif
</li>
