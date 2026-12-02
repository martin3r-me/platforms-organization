{{-- Kategorien der Einstellungen als Menü in der Actionbar (left-Slot) — innere Sidebars
     nutzen wir nicht mehr. Die Haupt-Sidebar hat nur einen Eintrag „Einstellungen".

     Erwartet: $aktiv — Schlüssel der offenen Kategorie. --}}
@php
    $gruppen = [
        'Struktur' => [
            ['key' => 'entity-types',       'label' => 'Einheitstypen',          'icon' => 'heroicon-o-cube',                   'route' => 'organization.settings.entity-types.index'],
            ['key' => 'entity-type-groups', 'label' => 'Typ-Gruppen',            'icon' => 'heroicon-o-rectangle-stack',        'route' => 'organization.settings.entity-type-groups.index'],
            ['key' => 'relation-types',     'label' => 'Beziehungstypen',        'icon' => 'heroicon-o-link',                   'route' => 'organization.settings.relation-types.index'],
        ],
        'Schnittstellen' => [
            ['key' => 'interlink-categories', 'label' => 'Kategorien',           'icon' => 'heroicon-o-tag',                    'route' => 'organization.settings.interlink-categories.index'],
            ['key' => 'interlink-types',      'label' => 'Typen',                'icon' => 'heroicon-o-arrows-right-left',      'route' => 'organization.settings.interlink-types.index'],
        ],
    ];
@endphp

<x-nx-dropdown label="Einstellungen" align="start">
    @foreach ($gruppen as $label => $eintraege)
        @unless ($loop->first)
            <x-nx-dropdown-divider />
        @endunless
        <div class="px-2.5 pb-1 pt-1.5 text-xs font-medium text-[color:var(--nx-faint)]">{{ $label }}</div>
        @foreach ($eintraege as $e)
            <x-nx-dropdown-item :href="route($e['route'])" wire:navigate :class="($aktiv ?? null) === $e['key'] ? 'font-semibold bg-[color:var(--nx-active)]' : ''">
                @svg($e['icon'], 'w-4 h-4 shrink-0 text-[color:var(--nx-muted)]')
                {{ $e['label'] }}
            </x-nx-dropdown-item>
        @endforeach
    @endforeach
</x-nx-dropdown>
