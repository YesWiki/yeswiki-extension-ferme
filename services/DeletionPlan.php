<?php

namespace YesWiki\Ferme\Service;

/** Which entries name which folder and belong to which account, read once: what two entries share must survive the deletion of one of them. */
class DeletionPlan
{
    private $byFolder = [];
    private $byOwner = [];

    /** Index the farm's entries, as EntryManager::search returns them. */
    public function index(array $entries): void
    {
        $this->byFolder = [];
        $this->byOwner = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $idFiche = (string)($entry['id_fiche'] ?? '');
            if ($idFiche === '') {
                continue;
            }
            $folder = (string)($entry['bf_dossier-wiki'] ?? '');
            if ($folder !== '') {
                $this->byFolder[$folder][] = $idFiche;
            }
            $owner = (string)($entry['owner'] ?? '');
            if ($owner !== '') {
                $this->byOwner[$owner][] = $idFiche;
            }
        }
    }

    /** The entries other than this one naming that folder. */
    public function others(string $folder, string $idFiche): array
    {
        return self::without($this->byFolder[$folder] ?? [], $idFiche);
    }

    /** The entries other than this one that account owns. */
    public function othersOwnedBy(string $owner, string $idFiche): array
    {
        return self::without($this->byOwner[$owner] ?? [], $idFiche);
    }

    /** An entry just deleted claims nothing any more. */
    public function forget(string $idFiche): void
    {
        $this->byFolder = self::forgetIn($this->byFolder, $idFiche);
        $this->byOwner = self::forgetIn($this->byOwner, $idFiche);
    }

    private static function forgetIn(array $index, string $idFiche): array
    {
        foreach ($index as $key => $entries) {
            $left = self::without($entries, $idFiche);
            if ($left === []) {
                unset($index[$key]);
            } else {
                $index[$key] = $left;
            }
        }

        return $index;
    }

    private static function without(array $entries, string $idFiche): array
    {
        return array_values(array_filter($entries, function (string $other) use ($idFiche) {
            return $other !== $idFiche;
        }));
    }
}
