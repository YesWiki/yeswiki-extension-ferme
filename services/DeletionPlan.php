<?php

namespace YesWiki\Ferme\Service;

/** Which entries name which folder and belong to which account, read once: what two entries share must survive the deletion of one of them. */
class DeletionPlan
{
    /** @var array<string, list<string>> */
    private array $byFolder = [];

    /** @var array<string, list<string>> */
    private array $byOwner = [];

    /** @param array<array-key, mixed> $entries as EntryManager::search returns them */
    public function index(array $entries): void
    {
        $this->byFolder = [];
        $this->byOwner = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $folder = (string)($entry['bf_dossier-wiki'] ?? '');
            $owner = (string)($entry['owner'] ?? '');
            $tag = (string)($entry['tag'] ?? '');
            if ($tag === '') {
                continue;
            }
            if ($folder !== '') {
                $this->byFolder[$folder][] = $tag;
            }
            if ($owner !== '') {
                $this->byOwner[$owner][] = $tag;
            }
        }
    }

    /** @return list<string> the entries other than this one naming that folder */
    public function others(string $folder, string $tag): array
    {
        return self::without($this->byFolder[$folder] ?? [], $tag);
    }

    /** @return list<string> the entries other than this one that account owns */
    public function othersOwnedBy(string $owner, string $tag): array
    {
        return self::without($this->byOwner[$owner] ?? [], $tag);
    }

    /** An entry just deleted claims nothing any more. */
    public function forget(string $tag): void
    {
        $this->byFolder = self::forgetIn($this->byFolder, $tag);
        $this->byOwner = self::forgetIn($this->byOwner, $tag);
    }

    /**
     * @param array<string, list<string>> $index
     *
     * @return array<string, list<string>>
     */
    private static function forgetIn(array $index, string $tag): array
    {
        foreach ($index as $key => $entries) {
            $left = self::without($entries, $tag);
            if ($left === []) {
                unset($index[$key]);
            } else {
                $index[$key] = $left;
            }
        }

        return $index;
    }

    /**
     * @param list<string> $entries
     *
     * @return list<string>
     */
    private static function without(array $entries, string $tag): array
    {
        return array_values(array_filter($entries, static fn (string $other): bool => $other !== $tag));
    }
}
