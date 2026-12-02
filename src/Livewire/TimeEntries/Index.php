<?php

namespace Platform\Organization\Livewire\TimeEntries;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Platform\Core\Models\Team;
use Platform\Organization\Models\OrganizationEntity;
use Platform\Organization\Models\OrganizationTimeEntry;
use Platform\Organization\Services\EntityDimensionBridge;
use Platform\Organization\Services\EntityHierarchyService;
use Platform\Organization\Services\PerspectiveService;

/**
 * Ist-Zeiten aus Sicht der aktiven Perspektive. Beantwortet drei Fragen:
 * Wohin geht die Zeit (je Bereich = direktes Kind der Perspektive), wer trägt sie
 * (Menschen, Agenten getrennt) und was ist im Einzelnen gebucht (Protokoll).
 * Agenten buchen viele Minuten-Takte — im Protokoll je Agent und Tag eine Zeile, aufklappbar.
 * Kein Geld: Abrechnung wird hier (noch) nicht genutzt.
 */
class Index extends Component
{
    public $search = '';
    public $selectedUserId = null;
    public $dateFrom = null;
    public $dateTo = null;

    /** Gewählter Bereich (Schlüssel aus areas()), filtert Personen und Protokoll. */
    public ?string $area = null;

    /** Sichtbare Tage im Protokoll; Übersicht zählt immer den ganzen Zeitraum. */
    public int $daysShown = self::DAYS_PAGE;

    private const DAYS_PAGE = 7;

    public function mount()
    {
        $this->setPeriod('month');
    }

    public function setPeriod(string $period): void
    {
        [$from, $to] = match ($period) {
            'week' => [now()->startOfWeek(), now()->endOfWeek()],
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
            'quarter' => [now()->startOfQuarter(), now()->endOfQuarter()],
            default => [now()->startOfMonth(), now()->endOfMonth()],
        };
        $this->dateFrom = $from->format('Y-m-d');
        $this->dateTo = $to->format('Y-m-d');
        $this->area = null;
        $this->daysShown = self::DAYS_PAGE;
    }

    public function setArea(?string $key): void
    {
        $this->area = $this->area === $key ? null : $key;
        $this->daysShown = self::DAYS_PAGE;
    }

    #[On('perspective-switched')]
    public function onPerspectiveSwitched(): void
    {
        $this->area = null;
        unset($this->perspective, $this->areaOf);
    }

    // ── Umfang ─────────────────────────────────────────────────

    #[Computed]
    public function rootTeam()
    {
        return Auth::user()?->currentTeamRelation?->getRootTeam();
    }

    #[Computed]
    public function relevantTeamIds()
    {
        $rootTeam = $this->rootTeam;
        if (! $rootTeam) {
            return [];
        }
        $teamIds = [$rootTeam->id];
        $this->collectChildTeamIds($rootTeam, $teamIds);

        return $teamIds;
    }

    protected function collectChildTeamIds(Team $team, array &$teamIds)
    {
        foreach ($team->childTeams()->get() as $childTeam) {
            $teamIds[] = $childTeam->id;
            $this->collectChildTeamIds($childTeam, $teamIds);
        }
    }

    #[Computed]
    public function perspective(): ?OrganizationEntity
    {
        $teamId = Auth::user()?->currentTeam?->id;

        return $teamId ? PerspectiveService::getActiveEntity($teamId) : null;
    }

    /**
     * Einheit → Bereich, in dem sie liegt (direktes Kind der Perspektive).
     * Die Perspektive selbst → 'root'. Was nicht darunter liegt, fehlt.
     */
    #[Computed]
    public function areaOf(): array
    {
        $root = $this->perspective;
        if (! $root) {
            return [];
        }
        $ids = resolve(EntityHierarchyService::class)->getAllDescendantMap([$root->id])[$root->id] ?? [];
        $parent = OrganizationEntity::whereIn('id', $ids)->pluck('parent_entity_id', 'id')->all();

        $map = [$root->id => 'root'];
        foreach ($ids as $id) {
            $cur = $id;
            for ($i = 0; $i < 50 && isset($parent[$cur]) && (int) $parent[$cur] !== $root->id; $i++) {
                $cur = (int) $parent[$cur];
            }
            $map[$id] = 'entity:' . $cur;
        }

        return $map;
    }

    /** IDs der Agenten (KI-Nutzer). */
    #[Computed]
    public function agentUserIds(): array
    {
        return \Platform\Core\Models\User::where('type', 'ai_user')->pluck('id')->all();
    }

    protected function isAgent(OrganizationTimeEntry $e): bool
    {
        return in_array((int) $e->user_id, $this->agentUserIds, true) || ((($e->metadata ?? [])['source'] ?? null) === 'agent');
    }

    /** Effektives Ende: nicht in der Zukunft — sonst vergleicht man einen halben mit einem ganzen Monat. */
    protected function periodBounds(): array
    {
        $from = Carbon::parse($this->dateFrom ?: now()->startOfMonth())->startOfDay();
        $to = Carbon::parse($this->dateTo ?: now())->endOfDay();
        if ($to->isFuture()) {
            $to = now()->endOfDay();
        }
        if ($to->lt($from)) {
            $to = $from->copy()->endOfDay();
        }

        return [$from, $to];
    }

    protected function baseQuery(Carbon $from, Carbon $to)
    {
        $query = OrganizationTimeEntry::query()
            ->whereIn('team_id', $this->relevantTeamIds ?: [0])
            ->resolvableContext()
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()]);

        if ($this->selectedUserId) {
            $query->where('user_id', $this->selectedUserId);
        }
        if ($this->search) {
            $query->where(function ($q) {
                $q->where('note', 'like', '%' . $this->search . '%')
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%' . $this->search . '%'));
            });
        }

        return $query;
    }

    #[Computed]
    public function timeEntries()
    {
        if (empty($this->relevantTeamIds)) {
            return collect();
        }
        [$from, $to] = $this->periodBounds();

        return $this->baseQuery($from, $to)
            ->with(['user', 'context'])
            ->orderBy('work_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /** Bereichs-Schlüssel je Eintrag: 'entity:{id}', 'root', 'outside' oder 'none'. */
    protected function areaKey(OrganizationTimeEntry $e): string
    {
        $entity = $this->contextToEntityMap[($e->context_type ?? '') . ':' . ($e->context_id ?? 0)] ?? null;
        if (! $entity) {
            return 'none';
        }

        return $this->areaOf[$entity->id] ?? 'outside';
    }

    #[Computed]
    public function areaFilteredEntries(): Collection
    {
        $entries = $this->timeEntries;

        return $this->area ? $entries->filter(fn ($e) => $this->areaKey($e) === $this->area)->values() : $entries;
    }

    // ── Übersicht ──────────────────────────────────────────────

    #[Computed]
    public function summary(): array
    {
        $entries = $this->timeEntries;
        $agent = $entries->filter(fn ($e) => $this->isAgent($e))->sum('minutes');
        $total = (int) $entries->sum('minutes');
        $none = (int) $entries->filter(fn ($e) => $this->areaKey($e) === 'none')->sum('minutes');

        // Vorperiode: gleich lang, direkt davor
        [$from, $to] = $this->periodBounds();
        $days = (int) round($from->diffInDays($to->copy()->startOfDay())) + 1;
        $prevTo = $from->copy()->subDay()->endOfDay();
        $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();
        $prev = ['human' => 0, 'agent' => 0];
        if (! empty($this->relevantTeamIds)) {
            foreach ($this->baseQuery($prevFrom, $prevTo)->get(['id', 'user_id', 'minutes', 'metadata']) as $e) {
                $prev[$this->isAgent($e) ? 'agent' : 'human'] += (int) $e->minutes;
            }
        }

        return [
            'total' => $total,
            'human' => $total - (int) $agent,
            'agent' => (int) $agent,
            'none' => $none,
            'prev' => $prev,
            'from' => $from,
            'to' => $to,
            'prev_from' => $prevFrom,
            'prev_to' => $prevTo,
        ];
    }

    /** Wohin geht die Zeit: je Bereich Stunden, Anteil Agenten und die größten Einheiten darin. */
    #[Computed]
    public function areas(): array
    {
        $root = $this->perspective;
        $rows = [];
        foreach ($this->timeEntries as $e) {
            $key = $this->areaKey($e);
            $rows[$key] ??= ['key' => $key, 'minutes' => 0, 'agent' => 0, 'units' => []];
            $rows[$key]['minutes'] += (int) $e->minutes;
            if ($this->isAgent($e)) {
                $rows[$key]['agent'] += (int) $e->minutes;
            }
            $entity = $this->contextToEntityMap[($e->context_type ?? '') . ':' . ($e->context_id ?? 0)] ?? null;
            if ($entity && 'entity:' . $entity->id !== $key) {
                $rows[$key]['units'][$entity->id] ??= ['name' => $entity->name, 'minutes' => 0];
                $rows[$key]['units'][$entity->id]['minutes'] += (int) $e->minutes;
            }
        }

        $areaIds = collect(array_keys($rows))->filter(fn ($k) => str_starts_with($k, 'entity:'))->map(fn ($k) => (int) substr($k, 7));
        $entities = OrganizationEntity::with('type:id,name')->whereIn('id', $areaIds)->get(['id', 'name', 'entity_type_id'])->keyBy('id');

        $out = collect($rows)->map(function ($r) use ($entities, $root) {
            $entity = str_starts_with($r['key'], 'entity:') ? $entities[(int) substr($r['key'], 7)] ?? null : null;
            $r['name'] = match ($r['key']) {
                'root' => ($root?->name ?? 'Perspektive') . ' direkt',
                'outside' => 'Außerhalb der Perspektive',
                'none' => 'Nicht verknüpft',
                default => $entity?->name ?? 'Unbekannt',
            };
            $r['type'] = $entity?->type?->name;
            $r['href'] = $entity ? route('organization.entities.show', $entity) : null;
            $r['units'] = collect($r['units'])->sortByDesc('minutes')->take(3)->values()->all();

            return $r;
        });

        // Echte Bereiche nach Stunden, die Sonderzeilen ans Ende
        $order = ['root' => 1, 'outside' => 2, 'none' => 3];

        return $out->sortBy(fn ($r) => [($order[$r['key']] ?? 0), -$r['minutes']])->values()->all();
    }

    /** Wer trägt: Menschen und Agenten getrennt, im gewählten Bereich. */
    #[Computed]
    public function people(): array
    {
        $out = ['human' => [], 'agent' => []];
        foreach ($this->areaFilteredEntries->groupBy('user_id') as $list) {
            $user = $list->first()->user;
            $kind = $this->isAgent($list->first()) ? 'agent' : 'human';
            $out[$kind][] = [
                'id' => $user?->id,
                'name' => $this->name($user?->name) ?? 'Unbekannt',
                'avatar' => $user?->avatar ? $user->avatarUrl() : null,
                'minutes' => (int) $list->sum('minutes'),
                'count' => $list->count(),
            ];
        }
        foreach ($out as $k => $list) {
            $out[$k] = collect($list)->sortByDesc('minutes')->values()->all();
        }

        return $out;
    }

    /**
     * Nicht verknüpft — was man beheben kann: gruppiert nach dem Objekt, das man an eine
     * Einheit hängen würde (bei Aufgaben das Projekt). Höchstens fünf.
     */
    #[Computed]
    public function unlinked(): array
    {
        $entries = $this->timeEntries->filter(fn ($e) => $this->areaKey($e) === 'none' && $e->context);
        if ($entries->isEmpty()) {
            return [];
        }
        $aliasOf = array_flip(Relation::morphMap());
        $registry = app(\Platform\Organization\Services\EntityLinkRegistry::class);
        $parentOf = [];
        $groups = [];
        foreach ($entries as $e) {
            $key = $e->context_type . ':' . $e->context_id;
            if (! array_key_exists($key, $parentOf)) {
                $parentOf[$key] = null;
                try {
                    $p = $registry->contextParent($aliasOf[$e->context_type] ?? $e->context_type, $e->context);
                    $class = $p ? (Relation::getMorphedModel($p[0]) ?? $p[0]) : null;
                    $model = $class && class_exists($class) ? $class::find($p[1]) : null;
                    if ($model) {
                        $parentOf[$key] = [$p[0] . ':' . $p[1], $this->displayName($model), $this->kindLabel($class)];
                    }
                } catch (\Throwable) {
                }
            }
            [$gKey, $gName, $gKind] = $parentOf[$key] ?? [$key, $this->displayName($e->context), $this->kindLabel($e->context_type)];
            $groups[$gKey] ??= ['name' => $gName, 'kind' => $gKind, 'minutes' => 0, 'count' => 0];
            $groups[$gKey]['minutes'] += (int) $e->minutes;
            $groups[$gKey]['count']++;
        }

        return collect($groups)->sortByDesc('minutes')->take(5)->values()->all();
    }

    // ── Protokoll ──────────────────────────────────────────────

    /** Tag → Einträge der Menschen + je Agent eine Sammelzeile. */
    #[Computed]
    public function days(): Collection
    {
        return $this->areaFilteredEntries
            ->groupBy(fn ($e) => $e->work_date->format('Y-m-d'))
            ->map(function ($list, $key) {
                [$agents, $humans] = $list->partition(fn ($e) => $this->isAgent($e));

                return [
                    'key' => $key,
                    'date' => $list->first()->work_date,
                    'minutes' => (int) $list->sum('minutes'),
                    'humans' => $humans->map(fn ($e) => $this->row($e))->values()->all(),
                    'agents' => $agents->groupBy('user_id')->map(fn ($g) => [
                        'name' => $this->name($g->first()->user?->name) ?? 'Agent',
                        'minutes' => (int) $g->sum('minutes'),
                        'count' => $g->count(),
                        'rows' => $g->map(fn ($e) => $this->row($e))->values()->all(),
                    ])->sortByDesc('minutes')->values()->all(),
                ];
            })
            ->sortByDesc('key')->values();
    }

    protected function row(OrganizationTimeEntry $e): array
    {
        $entity = $this->contextToEntityMap[($e->context_type ?? '') . ':' . ($e->context_id ?? 0)] ?? null;

        return [
            'id' => $e->id,
            'name' => $this->name($e->user?->name) ?? 'Unbekannt',
            'avatar' => $e->user?->avatar ? $e->user->avatarUrl() : null,
            'what' => $e->context ? $this->displayName($e->context) : null,
            'kind' => $e->context_type ? $this->kindLabel($e->context_type) : null,
            'unit' => $entity?->name,
            'note' => $e->note,
            'minutes' => (int) $e->minutes,
        ];
    }

    public function loadMoreDays(): void
    {
        $this->daysShown += self::DAYS_PAGE;
    }

    public function updated($property): void
    {
        if ($property !== 'daysShown') {
            $this->daysShown = self::DAYS_PAGE;
        }
    }

    #[Computed]
    public function availableUsers()
    {
        $teamIds = $this->relevantTeamIds;
        if (empty($teamIds)) {
            return collect();
        }

        return \Platform\Core\Models\User::whereHas('teams', fn ($q) => $q->whereIn('teams.id', $teamIds))
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn ($u) => ['value' => $u->id, 'label' => $this->name($u->name)]);
    }

    // ── Helfer ─────────────────────────────────────────────────

    /** „MAX WALTER" → „Max Walter"; gemischte Schreibweise bleibt. */
    protected function name(?string $name): ?string
    {
        $name = $name !== null ? trim($name) : null;
        if (! $name) {
            return null;
        }

        return mb_strtoupper($name) === $name ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name;
    }

    protected function displayName($model): ?string
    {
        return $model instanceof \Platform\Core\Contracts\HasDisplayName
            ? $model->getDisplayName()
            : ($model->name ?? $model->title ?? null);
    }

    /** Lesbare Art statt Klassenname: PlannerTask → Aufgabe. */
    protected function kindLabel(string $type): string
    {
        $base = class_basename(Relation::getMorphedModel($type) ?? $type);

        return match (true) {
            str_ends_with($base, 'Task') => 'Aufgabe',
            str_ends_with($base, 'Project') => 'Projekt',
            str_ends_with($base, 'Ticket'), str_ends_with($base, 'Issue') => 'Ticket',
            str_ends_with($base, 'Package') => 'Paket',
            str_ends_with($base, 'Meeting') => 'Meeting',
            default => Str::headline($base),
        };
    }

    /**
     * Reverse-Map "context_type:context_id" → Entity für die geladenen Einträge.
     *
     * Löst nur die Objekte auf, die in den Einträgen vorkommen: erst ihre eigenen
     * Entity-Links, für den Rest die Eltern-Kette laut Modul (HasContextParent,
     * Task → Projekt, Issue → Package …), bis zu MAX_PARENT_HOPS Schritte.
     */
    private const MAX_PARENT_HOPS = 3;

    #[Computed]
    public function contextToEntityMap()
    {
        $entries = $this->timeEntries;
        if ($entries->isEmpty()) {
            return collect();
        }

        $aliasOf = array_flip(\Illuminate\Database\Eloquent\Relations\Relation::morphMap());
        $registry = app(\Platform\Organization\Services\EntityLinkRegistry::class);

        // Objekt "alias:id" → Liste der Eintrags-Keys "FQCN:id", die es auflöst
        $origins = [];
        foreach ($entries as $e) {
            if (! $e->context_type || ! $e->context_id) {
                continue;
            }
            $entryKey = $e->context_type . ':' . $e->context_id;
            $alias = $aliasOf[$e->context_type] ?? $e->context_type;
            $origins[$alias . ':' . $e->context_id][$entryKey] = true;
        }

        $map = [];
        for ($hop = 0; $origins !== [] && $hop <= self::MAX_PARENT_HOPS; $hop++) {
            $idsByAlias = [];
            foreach (array_keys($origins) as $objKey) {
                [$alias, $id] = explode(':', $objKey, 2);
                $idsByAlias[$alias][] = (int) $id;
            }

            // 1) Eigene Links der Objekte (eine Query je Typ)
            foreach ($idsByAlias as $alias => $ids) {
                $types = array_values(array_unique(array_filter([$alias, \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($alias)])));
                foreach (EntityDimensionBridge::linksForLinkables($types, $ids, true) as $link) {
                    $linkAlias = $aliasOf[$link->linkable_type] ?? $link->linkable_type;
                    $objKey = $linkAlias . ':' . $link->linkable_id;
                    if (! $link->entity || ! isset($origins[$objKey])) {
                        continue;
                    }
                    foreach (array_keys($origins[$objKey]) as $entryKey) {
                        $map[$entryKey] ??= $link->entity;
                    }
                    unset($origins[$objKey]);
                }
            }

            // 2) Rest: Eltern-Objekt laut Modul, nächste Runde
            $next = [];
            foreach ($idsByAlias as $alias => $ids) {
                $class = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($alias) ?? $alias;
                $open = array_values(array_filter($ids, fn ($id) => isset($origins[$alias . ':' . $id])));
                if ($open === [] || ! class_exists($class)) {
                    continue;
                }
                foreach ($class::whereIn((new $class)->getKeyName(), $open)->get() as $model) {
                    $parent = $registry->contextParent($alias, $model);
                    if (! $parent) {
                        continue;
                    }
                    $parentKey = $parent[0] . ':' . (int) $parent[1];
                    $next[$parentKey] = ($next[$parentKey] ?? []) + $origins[$alias . ':' . $model->getKey()];
                }
            }
            $origins = $next;
        }

        return collect($map);
    }

    public function render()
    {
        return view('organization::livewire.time-entries.index')
            ->layout('platform::layouts.app');
    }
}
