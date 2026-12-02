{{--
    Ist-Zeiten aus Sicht der aktiven Perspektive: ein Satz, drei Zahlen, dann
    Wohin geht die Zeit (je Bereich) · Wer trägt · Nicht verknüpft · Protokoll.
    Kein Geld — Abrechnung wird hier nicht genutzt.
--}}
@php
    use Platform\Organization\Models\OrganizationTimeEntry as TE;

    $h = fn ($m) => number_format($m / 60, 1, ',', '.') . ' h';
    $s = $this->summary;
    $areas = $this->areas;
    $people = $this->people;
    $unlinked = $this->unlinked;
    $allDays = $this->days;
    $days = $allDays->take($daysShown);
    $root = $this->perspective;
    $max = max(1, collect($areas)->max('minutes') ?? 0);

    $span = fn ($a, $b) => $a->isSameDay($b)
        ? $a->locale('de')->isoFormat('D. MMM')
        : ($a->isSameMonth($b) ? $a->format('j.') . '–' . $b->locale('de')->isoFormat('D. MMM') : $a->locale('de')->isoFormat('D. MMM') . ' – ' . $b->locale('de')->isoFormat('D. MMM'));
    $delta = function ($cur, $prev) use ($s, $span) {
        if ($prev <= 0) {
            return $cur > 0 ? 'davor nichts' : null;
        }
        $p = round(($cur - $prev) / $prev * 100);

        return ($p > 0 ? '+' : ($p < 0 ? '−' : '±')) . abs($p) . ' % ggü. ' . $span($s['prev_from'], $s['prev_to']);
    };
    $share = $s['total'] > 0 ? round($s['none'] / $s['total'] * 100) : 0;
    $selected = $area ? collect($areas)->firstWhere('key', $area) : null;
    $periodLabel = $span(\Carbon\Carbon::parse($dateFrom), \Carbon\Carbon::parse($dateTo));
@endphp

<x-ui-page>
    <x-slot name="navbar">
        <x-ui-page-navbar title="Ist-Zeiten" icon="heroicon-o-clock" />
    </x-slot>


    <x-slot name="actionbar">
        <x-ui-page-actionbar :breadcrumbs="[
            ['label' => 'Organisation', 'href' => route('organization.dashboard'), 'icon' => 'building-office'],
            ['label' => 'Ist-Zeiten'],
        ]">
            <x-slot name="left">
                <div class="flex items-center gap-2">
                    <div class="w-52">
                        <x-nx-input-text name="search" size="sm" placeholder="Notiz oder Person…" wire:model.live.debounce.400ms="search" />
                    </div>
                    <x-nx-dropdown :label="$periodLabel" align="start" width="w-64">
                        @foreach (['week' => 'Diese Woche', 'month' => 'Dieser Monat', 'last_month' => 'Letzter Monat', 'quarter' => 'Dieses Quartal'] as $k => $label)
                            <x-nx-dropdown-item wire:click="setPeriod('{{ $k }}')">{{ $label }}</x-nx-dropdown-item>
                        @endforeach
                        <x-nx-dropdown-divider />
                        <div class="grid grid-cols-2 gap-2 px-2.5 pb-2 pt-1">
                            <x-nx-input-date name="dateFrom" label="Von" size="sm" wire:model.live="dateFrom" :value="$dateFrom" />
                            <x-nx-input-date name="dateTo" label="Bis" size="sm" wire:model.live="dateTo" :value="$dateTo" />
                        </div>
                    </x-nx-dropdown>
                    <div class="w-44">
                        <x-nx-input-select name="selectedUserId" size="sm" wire:model.live="selectedUserId"
                            :options="$this->availableUsers->all()" nullable nullLabel="Alle Personen" />
                    </div>
                </div>
            </x-slot>
        </x-ui-page-actionbar>
    </x-slot>

    <x-ui-page-container width="contained">
        <div class="space-y-5">
            <div>
                <div class="flex flex-wrap items-baseline gap-2">
                    <h1 class="m-0 text-2xl font-semibold tracking-tight text-[color:var(--nx-text)]">Ist-Zeiten</h1>
                    <span class="text-sm text-[color:var(--nx-muted)]">{{ $root?->name ?? 'Organisation' }} · {{ $span($s['from'], $s['to']) }} {{ $s['to']->year }}</span>
                </div>
                @if ($s['total'] > 0)
                    <p class="mb-0 mt-2 max-w-3xl text-[15px] leading-relaxed text-[color:var(--nx-text)]">
                        {{ $h($s['total']) }} erfasst — {{ $h($s['human']) }} von Menschen, {{ $h($s['agent']) }} von Agenten.
                        @if ($s['none'] > 0)
                            {{ $h($s['none']) }} ({{ $share }} %) hängen an keiner Einheit.
                        @else
                            Alles ist einer Einheit zugeordnet.
                        @endif
                    </p>
                @endif
            </div>

            @if ($s['total'] === 0)
                <x-nx-card flush>
                    <x-nx-empty icon="heroicon-o-clock">Keine Zeiteinträge im Zeitraum.</x-nx-empty>
                </x-nx-card>
            @else
                <x-nx-stat-grid cols="3">
                    <x-nx-stat label="Menschen" :value="$h($s['human'])" :hint="$delta($s['human'], $s['prev']['human'])" icon="heroicon-o-user" />
                    <x-nx-stat label="Agenten" :value="$h($s['agent'])" :hint="$delta($s['agent'], $s['prev']['agent'])" icon="heroicon-o-cpu-chip" />
                    <x-nx-stat label="Nicht verknüpft" :value="$h($s['none'])" :hint="$share . ' % der Zeit'" icon="heroicon-o-link-slash"
                        :accent="$share >= 20 ? 'var(--nx-warning)' : null" />
                </x-nx-stat-grid>

                <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
                    {{-- Wohin geht die Zeit: je Bereich (direktes Kind der Perspektive) --}}
                    <x-nx-panel flush title="Wohin geht die Zeit" subtitle="je Bereich — anklicken filtert Personen und Protokoll" class="lg:col-span-2">
                        @foreach ($areas as $a)
                            @php $on = $area === $a['key']; @endphp
                            <button type="button" wire:click="setArea('{{ $a['key'] }}')" wire:key="a-{{ $a['key'] }}"
                                class="block w-full border-b border-[color:var(--nx-line)] px-4 py-2.5 text-left last:border-0 hover:bg-[color:var(--nx-hover)] {{ $on ? 'bg-[color:var(--nx-accent-soft)]' : '' }}">
                                <div class="flex items-center gap-3 text-sm">
                                    <span class="min-w-0 flex-1 truncate {{ $a['key'] === 'none' || $a['key'] === 'outside' ? 'text-[color:var(--nx-muted)]' : 'font-medium text-[color:var(--nx-text)]' }}">
                                        {{ $a['name'] }}
                                        @if ($a['type'])
                                            <span class="ml-1 text-xs font-normal text-[color:var(--nx-faint)]">{{ $a['type'] }}</span>
                                        @endif
                                    </span>
                                    <span class="hidden w-32 sm:block">
                                        <span class="flex h-1.5 overflow-hidden rounded-full bg-[color:var(--nx-accent-soft)]">
                                            <span class="h-1.5 bg-[color:var(--nx-accent)]" style="width: {{ round(($a['minutes'] - $a['agent']) / $max * 100, 1) }}%"></span>
                                            <span class="h-1.5 bg-[color:var(--nx-faint)]" style="width: {{ round($a['agent'] / $max * 100, 1) }}%"></span>
                                        </span>
                                    </span>
                                    <span class="w-16 shrink-0 text-right font-medium tabular-nums text-[color:var(--nx-text)]">{{ $h($a['minutes']) }}</span>
                                </div>
                                @if ($a['units'] !== [] || $a['agent'] > 0)
                                    <div class="mt-0.5 truncate text-xs text-[color:var(--nx-faint)]">
                                        {{ collect($a['units'])->map(fn ($u) => $u['name'] . ' ' . $h($u['minutes']))->implode(' · ') }}@if ($a['agent'] > 0){{ $a['units'] !== [] ? ' · ' : '' }}davon Agenten {{ $h($a['agent']) }}@endif
                                    </div>
                                @endif
                            </button>
                        @endforeach
                    </x-nx-panel>

                    <div class="space-y-5">
                        {{-- Wer trägt --}}
                        <x-nx-panel flush title="Wer trägt" :subtitle="$selected ? 'in ' . $selected['name'] : null">
                            @forelse ($people['human'] as $p)
                                <div class="flex items-center gap-2 border-b border-[color:var(--nx-line)] px-4 py-2 text-sm last:border-0">
                                    @if ($p['avatar'])
                                        <img src="{{ $p['avatar'] }}" loading="lazy" alt="" class="h-5 w-5 rounded-[5px] object-cover" />
                                    @else
                                        <span class="flex h-5 w-5 items-center justify-center rounded-[5px] bg-[color:var(--nx-accent-soft)] text-[10px] font-medium">{{ mb_substr($p['name'], 0, 1) }}</span>
                                    @endif
                                    <span class="min-w-0 flex-1 truncate text-[color:var(--nx-text)]">{{ $p['name'] }}</span>
                                    <span class="tabular-nums text-[color:var(--nx-text)]">{{ $h($p['minutes']) }}</span>
                                </div>
                            @empty
                                <p class="m-0 px-4 py-3 text-sm text-[color:var(--nx-muted)]">Keine Buchungen von Menschen.</p>
                            @endforelse
                            @if ($people['agent'] !== [])
                                <div class="border-t border-[color:var(--nx-line)] bg-[color:var(--nx-bg)] px-4 py-1.5 text-xs font-medium text-[color:var(--nx-muted)]">Agenten</div>
                                @foreach ($people['agent'] as $p)
                                    <div class="flex items-center gap-2 border-b border-[color:var(--nx-line)] px-4 py-1.5 text-xs last:border-0">
                                        @svg('heroicon-o-cpu-chip', 'h-3.5 w-3.5 shrink-0 text-[color:var(--nx-faint)]')
                                        <span class="min-w-0 flex-1 truncate text-[color:var(--nx-muted)]">{{ $p['name'] }}</span>
                                        <span class="text-[color:var(--nx-faint)]">{{ $p['count'] }} Buchungen</span>
                                        <span class="w-12 text-right tabular-nums text-[color:var(--nx-muted)]">{{ $h($p['minutes']) }}</span>
                                    </div>
                                @endforeach
                            @endif
                        </x-nx-panel>

                        {{-- Nicht verknüpft: was man an eine Einheit hängen sollte --}}
                        @if ($unlinked !== [])
                            <x-nx-panel flush title="Zuordnen" subtitle="größte Posten ohne Einheit">
                                @foreach ($unlinked as $u)
                                    <div class="flex items-baseline gap-2 border-b border-[color:var(--nx-line)] px-4 py-2 text-sm last:border-0">
                                        <span class="min-w-0 flex-1 truncate text-[color:var(--nx-text)]" title="{{ $u['name'] }}">{{ $u['name'] ?? 'Unbekannt' }}</span>
                                        <span class="shrink-0 text-xs text-[color:var(--nx-faint)]">{{ $u['kind'] }}</span>
                                        <span class="w-12 shrink-0 text-right tabular-nums text-[color:var(--nx-muted)]">{{ $h($u['minutes']) }}</span>
                                    </div>
                                @endforeach
                            </x-nx-panel>
                        @endif
                    </div>
                </div>

                {{-- Protokoll: Menschen einzeln, Agenten je Tag gebündelt (aufklappbar).
                     Schlichtes Markup — das sind schnell mehrere hundert Zeilen. --}}
                <x-nx-panel flush title="Protokoll" :subtitle="$selected ? 'nur ' . $selected['name'] : 'alle Bereiche'">
                    @if ($selected)
                        <x-slot name="actions">
                            <button type="button" wire:click="setArea(null)" class="text-xs font-medium text-[color:var(--nx-muted)] hover:text-[color:var(--nx-text)]">Filter aufheben</button>
                        </x-slot>
                    @endif
                    @forelse ($days as $d)
                        <div wire:key="d-{{ $d['key'] }}">
                            <div class="flex items-baseline justify-between border-b border-[color:var(--nx-line)] bg-[color:var(--nx-bg)] px-4 py-2">
                                <span class="text-sm font-semibold text-[color:var(--nx-text)]">{{ $d['date']->locale('de')->isoFormat('dddd, D. MMMM') }}</span>
                                <span class="text-sm font-semibold tabular-nums text-[color:var(--nx-text)]">{{ $h($d['minutes']) }}</span>
                            </div>
                            @foreach ($d['humans'] as $r)
                                <div class="grid grid-cols-[minmax(0,10rem)_minmax(0,1fr)_4.5rem] items-start gap-3 border-b border-[color:var(--nx-line)] px-4 py-2 text-sm md:grid-cols-[10rem_minmax(0,16rem)_minmax(0,1fr)_4.5rem]">
                                    <div class="flex min-w-0 items-center gap-2">
                                        @if ($r['avatar'])
                                            <img src="{{ $r['avatar'] }}" loading="lazy" alt="" class="h-5 w-5 rounded-[5px] object-cover" />
                                        @else
                                            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-[5px] bg-[color:var(--nx-accent-soft)] text-[10px] font-medium">{{ mb_substr($r['name'], 0, 1) }}</span>
                                        @endif
                                        <span class="truncate text-[color:var(--nx-text)]">{{ $r['name'] }}</span>
                                    </div>
                                    <div class="min-w-0">
                                        <div class="truncate text-[color:var(--nx-text)]" title="{{ $r['what'] }}">{{ $r['what'] ?? '–' }}</div>
                                        <div class="truncate text-xs text-[color:var(--nx-faint)]">{{ $r['kind'] }}@if ($r['unit']) · {{ $r['unit'] }}@endif</div>
                                        @if ($r['note'])
                                            <div class="mt-0.5 line-clamp-2 text-xs text-[color:var(--nx-muted)] md:hidden">{{ $r['note'] }}</div>
                                        @endif
                                    </div>
                                    <div class="hidden min-w-0 md:block">
                                        @if ($r['note'])
                                            <div class="line-clamp-2 text-[color:var(--nx-muted)]" title="{{ $r['note'] }}">{{ $r['note'] }}</div>
                                        @endif
                                    </div>
                                    <div class="text-right font-medium tabular-nums text-[color:var(--nx-text)]">{{ TE::formatMinutes($r['minutes']) }}</div>
                                </div>
                            @endforeach
                            @foreach ($d['agents'] as $g)
                                <div x-data="{ open: false }" class="border-b border-[color:var(--nx-line)]">
                                    <button type="button" x-on:click="open = !open" class="flex w-full items-center gap-2 px-4 py-1.5 text-left text-xs hover:bg-[color:var(--nx-hover)]">
                                        @svg('heroicon-o-cpu-chip', 'h-3.5 w-3.5 shrink-0 text-[color:var(--nx-faint)]')
                                        <span class="font-medium text-[color:var(--nx-muted)]">{{ $g['name'] }}</span>
                                        <span class="text-[color:var(--nx-faint)]">{{ $g['count'] }} {{ $g['count'] === 1 ? 'Buchung' : 'Buchungen' }}</span>
                                        <span class="flex-1"></span>
                                        <span class="tabular-nums text-[color:var(--nx-muted)]">{{ TE::formatMinutes($g['minutes']) }}</span>
                                        <span class="text-[color:var(--nx-faint)]" x-text="open ? '▾' : '▸'"></span>
                                    </button>
                                    <div x-show="open" x-cloak class="pb-1">
                                        @foreach ($g['rows'] as $r)
                                            <div class="flex items-baseline gap-3 px-4 py-1 pl-10 text-xs">
                                                <span class="min-w-0 flex-1 text-[color:var(--nx-muted)]">{{ $r['note'] ?: ($r['what'] ?? '–') }}@if ($r['unit'])<span class="text-[color:var(--nx-faint)]"> · {{ $r['unit'] }}</span>@endif</span>
                                                <span class="shrink-0 tabular-nums text-[color:var(--nx-faint)]">{{ TE::formatMinutes($r['minutes']) }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <p class="m-0 px-4 py-3 text-sm text-[color:var(--nx-muted)]">Keine Buchungen in diesem Bereich.</p>
                    @endforelse
                    @if ($allDays->count() > $days->count())
                        <div class="flex items-center justify-between px-4 py-2.5">
                            <span class="text-xs text-[color:var(--nx-faint)]">{{ $days->count() }} von {{ $allDays->count() }} Tagen</span>
                            <x-nx-button size="sm" wire:click="loadMoreDays">
                                <span wire:loading.remove wire:target="loadMoreDays">Weitere Tage laden</span>
                                <span wire:loading wire:target="loadMoreDays">Lädt…</span>
                            </x-nx-button>
                        </div>
                    @endif
                </x-nx-panel>
            @endif
        </div>
    </x-ui-page-container>
</x-ui-page>
