{{--
    Mis pruebas: the files of the current version of every own evidence, by kind, searched, ordered and in pages, with
    the space they take. Ver and Descargar go through the routes of the evidence, so they ask for the same permissions.
--}}
@use('App\Models\File')
@php
    $columns = $sort->columns([
        ['label' => 'Archivo', 'key' => 'name'],
        ['label' => 'Tipo', 'key' => 'kind', 'hide' => true],
        ['label' => 'Tamaño', 'key' => 'size', 'align' => 'end'],
        ['label' => 'Evidencia', 'key' => 'evidence'],
        ['label' => 'Subida', 'key' => 'created'],
        ['label' => 'Acciones', 'srOnly' => true],
    ]);
@endphp
<x-layout.app title="Mis pruebas" :breadcrumbs="[['label' => 'Inicio', 'href' => route('home')], ['label' => 'Mis pruebas']]">
    <x-ui.page-header title="Mis pruebas">
        <x-slot:meta>
            <span id="proofs-space">{{ $files }} {{ $files === 1 ? 'archivo' : 'archivos' }} ·
                <strong class="text-ink">{{ File::humanSize($space) }}</strong> ocupados</span>
        </x-slot:meta>
        <x-slot:actions>
            <x-ui.button variant="ghost" icon="download" :href="route('evidence.archive')">Descargar copia</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.table caption="Mis pruebas" :columns="$columns" :paginator="$proofs" filterable count-label="pruebas"
        count-singular="prueba" filter-placeholder="Buscar por archivo o evidencia">
        @if (count($tabs) > 1)
            <x-slot:toolbar>
                <x-ui.tabs label="Filtrar pruebas por tipo" :items="$tabs" />
            </x-slot:toolbar>
        @endif
        @foreach ($proofs as $proof)
            @php
                $file = $proof->file;
                $fileKind = $file->kind();
                $fullName = $file->name . '.' . strtolower((string) $file->type);
                $evidenceHref = route('evidence.view', ['id' => $proof->evidence_id]);
            @endphp
            <x-ui.table.row>
                <x-ui.table.cell label="Archivo" primary>
                    <span class="flex min-w-0 items-center gap-2">
                        <x-ui.icon :name="$fileKind->icon()" class="size-4 shrink-0 text-ink-muted" />
                        <span class="min-w-0 break-words">{{ $fullName }}</span>
                    </span>
                </x-ui.table.cell>
                <x-ui.table.cell label="Tipo" hide>{{ $fileKind->label() }}</x-ui.table.cell>
                <x-ui.table.cell label="Tamaño" numeric meta>{{ File::humanSize($file->size) }}</x-ui.table.cell>
                <x-ui.table.cell label="Evidencia">
                    <a href="{{ $evidenceHref }}" class="break-words">{{ $proof->evidence->title }}</a>
                </x-ui.table.cell>
                <x-ui.table.cell label="Subida" meta><x-ui.time :value="$proof->created_at" inline short /></x-ui.table.cell>
                <x-ui.table.cell actions>
                    <div class="flex items-center justify-end gap-1">
                        @if ($file->previewMime() !== null)
                            <x-ui.button icon-only icon="eye" :label="'Ver ' . $fullName" :href="route('proof.view', ['id' => $proof->id])" target="_blank"
                                rel="noopener" variant="ghost" size="sm" dim />
                        @endif
                        <x-ui.button icon-only icon="download" :label="'Descargar ' . $fullName" :href="route('proof.download', ['id' => $proof->id])" variant="ghost"
                            size="sm" dim />
                    </div>
                </x-ui.table.cell>
            </x-ui.table.row>
        @endforeach
        @if ($proofs->isEmpty() && ($term !== null || $kind !== null))
            <x-slot:empty>
                <x-ui.empty icon="paperclip" title="Ninguna prueba coincide con el filtro" size="sm"
                    :level="2" />
            </x-slot:empty>
        @elseif ($proofs->isEmpty())
            <x-slot:empty>
                <x-ui.empty icon="paperclip" title="Aún no has subido pruebas" size="sm" :level="2">
                    <x-slot:actions>
                        <x-ui.button :href="route('evidence.list')" icon="file-text">Ir a mis evidencias</x-ui.button>
                    </x-slot:actions>
                </x-ui.empty>
            </x-slot:empty>
        @else
            <x-slot:footer>
                <span>{{ $proofs->total() }} {{ $proofs->total() === 1 ? 'prueba' : 'pruebas' }} ·
                    {{ File::humanSize($listed) }}</span>
            </x-slot:footer>
        @endif
    </x-ui.table>
</x-layout.app>
