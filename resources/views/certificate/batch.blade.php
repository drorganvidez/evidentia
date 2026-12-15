{{-- Batch issuance of diplomas from a spreadsheet, with preview before confirming and ZIP download afterwards --}}
<x-layout.app title="Emitir diplomas en lote" :breadcrumbs="[
    ['label' => 'Inicio', 'href' => route('home')],
    ['label' => 'Certificados y diplomas', 'href' => route('certificate.index')],
    ['label' => 'Emitir en lote'],
]">
    <x-ui.page-header title="Emitir diplomas en lote"
        lede="Sube una hoja de cálculo para revisar qué filas se emparejan con una cuenta, cuáles irán con nombre libre y cuáles tienen errores antes de confirmar." />

    @if ($issued->isNotEmpty())
        <x-ui.card title="Lote emitido" :level="2" class="mb-6">
            <div class="grid gap-4">
                <x-ui.alert tone="accepted" role="status" title="Diplomas creados">
                    Se han emitido {{ $issued->count() }}
                    {{ $issued->count() === 1 ? 'diploma' : 'diplomas' }} con su código de verificación.
                </x-ui.alert>
                <div class="flex flex-wrap items-center gap-3">
                    <x-ui.button variant="primary" icon="download" :href="route('certificate.batch.zip')">Descargar ZIP con
                        los PDF</x-ui.button>
                    <x-ui.button variant="ghost" :href="route('certificate.index')">Ver todos los
                        certificados</x-ui.button>
                </div>
            </div>
        </x-ui.card>
    @endif

    @if ($preview !== null)
        @php
            $counts = $preview['counts'];
        @endphp
        <x-ui.card title="Vista previa del lote" :level="2" class="mb-6">
            <div class="grid gap-5">
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.badge tone="accepted" size="sm">{{ $counts['matched'] }} con cuenta</x-ui.badge>
                    <x-ui.badge tone="notice" size="sm">{{ $counts['free'] }} con nombre libre</x-ui.badge>
                    @if ($counts['error'] > 0)
                        <x-ui.badge tone="rejected" size="sm">{{ $counts['error'] }} con errores</x-ui.badge>
                    @endif
                </div>

                @if ($counts['error'] > 0)
                    <x-ui.alert tone="pending" role="status" title="Hay filas con errores">
                        Las filas marcadas como error se omitirán al confirmar. Si prefieres corregirlas primero, sube de
                        nuevo la hoja.
                    </x-ui.alert>
                @endif

                <x-ui.table caption="Filas leídas de la hoja" :cards="false" density="compact" :columns="[
                    ['label' => 'Fila'],
                    ['label' => 'Estado'],
                    ['label' => 'Persona'],
                    ['label' => 'Motivo'],
                    ['label' => 'Horas'],
                    ['label' => 'Fecha'],
                ]">
                    @foreach ($preview['rows'] as $row)
                        <x-ui.table.row>
                            <x-ui.table.cell meta>{{ $row['line'] }}</x-ui.table.cell>
                            <x-ui.table.cell>
                                @if ($row['status'] === 'matched')
                                    <x-ui.badge tone="accepted" size="sm">Cuenta</x-ui.badge>
                                @elseif ($row['status'] === 'free')
                                    <x-ui.badge tone="notice" size="sm">Nombre libre</x-ui.badge>
                                @else
                                    <x-ui.badge tone="rejected" size="sm">Error</x-ui.badge>
                                @endif
                            </x-ui.table.cell>
                            <x-ui.table.cell primary>
                                {{ $row['recipient_name'] !== '' ? $row['recipient_name'] : '—' }}
                                @if ($row['user_label'])
                                    <span class="mt-0.5 block text-sm text-ink-muted">{{ $row['user_label'] }}</span>
                                @elseif ($row['uvus'] !== '' || $row['email'] !== '')
                                    <span class="mt-0.5 block text-sm text-ink-muted">{{ $row['uvus'] !== '' ? $row['uvus'] : $row['email'] }}</span>
                                @endif
                                @if ($row['errors'] !== [])
                                    <span class="mt-1 block text-sm text-rejected-ink">{{ implode(' ', $row['errors']) }}</span>
                                @endif
                            </x-ui.table.cell>
                            <x-ui.table.cell>
                                {{ $row['title'] !== '' ? $row['title'] : '—' }}
                                @if ($row['body'])
                                    <span class="mt-0.5 block text-sm text-ink-muted">{{ $row['body'] }}</span>
                                @endif
                            </x-ui.table.cell>
                            <x-ui.table.cell meta>
                                @if ($row['hours'] !== null)
                                    <x-ui.hours :value="$row['hours']" />
                                @else
                                    —
                                @endif
                            </x-ui.table.cell>
                            <x-ui.table.cell meta>{{ $row['issued_at'] ?? '—' }}</x-ui.table.cell>
                        </x-ui.table.row>
                    @endforeach
                </x-ui.table>

                <div class="flex flex-wrap items-center gap-3">
                    @if ($counts['valid'] > 0)
                        <form method="post" action="{{ route('certificate.batch.confirm') }}">
                            @csrf
                            <x-ui.button type="submit" variant="primary" icon="award">Confirmar y emitir
                                {{ $counts['valid'] }}
                                {{ $counts['valid'] === 1 ? 'diploma' : 'diplomas' }}</x-ui.button>
                        </form>
                    @endif
                    <x-ui.button variant="ghost" :href="route('certificate.index')">Cancelar</x-ui.button>
                </div>
            </div>
        </x-ui.card>
    @endif

    <div class="grid grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-2 lg:gap-8">
        <x-ui.card title="Hoja de cálculo" :level="2">
            <x-ui.form :action="route('certificate.batch.preview')" id="certificate-batch-form" busy-label="Analizando"
                :fields="['files' => 'Hoja de cálculo']">
                <x-ui.upload name="files[]" :url="route('xls.upload.process')" :revert-url="route('upload.revert')" :remove-url="route('xls.upload.remove', 'NAME')"
                    accept=".xls,.xlsx,.csv" :multiple="false" :max-files="1"
                    label="Arrastra aquí la hoja de cálculo o pulsa para elegirla"
                    hint="Excel (.xls o .xlsx) o CSV · una fila por cada diploma" />
                <x-slot:actions>
                    <x-ui.button type="submit" variant="primary" icon="import">Previsualizar lote</x-ui.button>
                    <x-ui.button variant="ghost" :href="route('certificate.index')">Cancelar</x-ui.button>
                </x-slot:actions>
            </x-ui.form>
        </x-ui.card>

        <div class="grid content-start gap-4">
            <x-ui.table caption="Columnas de la hoja" show-caption :cards="false" density="compact" :columns="[
                ['label' => 'Columna'],
                ['label' => 'Uso'],
            ]">
                <x-ui.table.row>
                    <x-ui.table.cell><span class="font-mono">uvus</span> / <span class="font-mono">correo</span></x-ui.table.cell>
                    <x-ui.table.cell>Opcional; empareja el diploma con una cuenta de Evidentia</x-ui.table.cell>
                </x-ui.table.row>
                <x-ui.table.row>
                    <x-ui.table.cell><span class="font-mono">nombre</span></x-ui.table.cell>
                    <x-ui.table.cell>Obligatorio si no hay cuenta; si hay cuenta, sustituye su nombre</x-ui.table.cell>
                </x-ui.table.row>
                <x-ui.table.row>
                    <x-ui.table.cell><span class="font-mono">motivo</span></x-ui.table.cell>
                    <x-ui.table.cell>Obligatorio; texto del reconocimiento</x-ui.table.cell>
                </x-ui.table.row>
                <x-ui.table.row>
                    <x-ui.table.cell><span class="font-mono">texto</span></x-ui.table.cell>
                    <x-ui.table.cell>Opcional; nota adicional bajo el motivo</x-ui.table.cell>
                </x-ui.table.row>
                <x-ui.table.row>
                    <x-ui.table.cell><span class="font-mono">horas</span></x-ui.table.cell>
                    <x-ui.table.cell>Opcional; número de horas (acepta punto o coma)</x-ui.table.cell>
                </x-ui.table.row>
                <x-ui.table.row>
                    <x-ui.table.cell><span class="font-mono">fecha</span></x-ui.table.cell>
                    <x-ui.table.cell>Obligatorio; formato AAAA-MM-DD o DD/MM/AAAA</x-ui.table.cell>
                </x-ui.table.row>
            </x-ui.table>
        </div>
    </div>
</x-layout.app>
