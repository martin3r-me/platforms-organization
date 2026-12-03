<?php

namespace Platform\Organization\Services;

use Platform\Organization\Models\OrganizationTimeEntry;

/**
 * Persönliche Zeit-Aktionen (user-scoped) für die persönliche Sicht (home).
 *
 * Schreib-Naht als Gegenstück zum Lesekontrakt PersonTimeSummary: kapselt die
 * act-in-place-Verben auf „Meine Zeiten" (buchen, bearbeiten, löschen), damit
 * home nicht am Modell hängt. Zeit wird immer AUF einen Kontext gebucht
 * (context_type/context_id sind NOT NULL) — ein kontextloser „persönlicher"
 * Eintrag existiert nicht; gebucht wird deshalb auf eine konkrete Entity
 * (z. B. eine Aufgabe). Bearbeiten/Löschen sind ownership-geprüft (user_id).
 */
class PersonTimeActions
{
    public function __construct(private StoreTimeEntry $store)
    {
    }

    /**
     * Zeit auf einen Kontext (z. B. eine Aufgabe) buchen. Delegiert an den
     * kanonischen StoreTimeEntry-Service (KeyResult-Bezug etc. inklusive).
     */
    public function book(
        int $userId,
        int $teamId,
        int $minutes,
        string $workDate,
        ?string $note,
        string $contextType,
        int $contextId,
    ): OrganizationTimeEntry {
        return $this->store->store([
            'team_id'      => $teamId,
            'user_id'      => $userId,
            'context_type' => $contextType,
            'context_id'   => $contextId,
            'work_date'    => $workDate,
            'minutes'      => $minutes,
            'note'         => $note,
        ]);
    }

    /**
     * Minuten/Notiz eines eigenen Eintrags ändern. Gibt false zurück, wenn der
     * Eintrag nicht gefunden wird oder nicht dem User gehört.
     */
    public function updateEntry(int $userId, int $entryId, ?int $minutes = null, ?string $note = null): bool
    {
        $entry = $this->ownEntry($userId, $entryId);
        if (! $entry) {
            return false;
        }

        $changes = [];
        if ($minutes !== null && $minutes > 0) {
            $changes['minutes'] = $minutes;
        }
        if ($note !== null) {
            $changes['note'] = $note;
        }
        if ($changes) {
            $entry->update($changes);
        }

        return true;
    }

    /**
     * Eigenen Eintrag löschen. Gibt false zurück, wenn nicht gefunden / fremd.
     */
    public function deleteEntry(int $userId, int $entryId): bool
    {
        $entry = $this->ownEntry($userId, $entryId);
        if (! $entry) {
            return false;
        }

        $entry->delete();

        return true;
    }

    private function ownEntry(int $userId, int $entryId): ?OrganizationTimeEntry
    {
        return OrganizationTimeEntry::query()
            ->where('id', $entryId)
            ->where('user_id', $userId)
            ->first();
    }
}
