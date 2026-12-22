<?php

namespace App\Actions\Talkgroups;

use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Sdrtrunk\AliasSheet;
use App\Sdrtrunk\ApiException;
use InvalidArgumentException;

/**
 * Makes the changes of the talkgroup editor in sdrtrunk, one alias at a time. Each change only sends the columns that
 * were changed, to the alias as sdrtrunk has it now, so that it doesn't undo what was changed elsewhere.
 *
 * @phpstan-import-type Row from AliasSheet
 *
 * @phpstan-type Change array{key: string, id: int|null, values: array<string, string>, delete: bool}
 * @phpstan-type Result array{key: string, row: Row|null, error: string|null}
 */
class SaveAliasChanges
{
    /**
     * @param  list<Change>  $changes
     * @return list<Result> one for each change, in the same order. A deleted alias has no row.
     */
    public function __invoke(Instance $instance, array $changes): array
    {
        $client = $instance->client();
        $results = [];

        foreach ($changes as $change) {
            try {
                $row = null;

                if ($change['id'] === null) {
                    $row = $change['delete'] ? null : AliasSheet::row($client->createAlias(AliasSheet::changes($change['values'])));
                } else {
                    ['alias' => $alias, 'version' => $version] = $client->alias($change['id']);

                    if ($change['delete']) {
                        $client->deleteAlias($change['id'], $version);
                    } else {
                        $patch = AliasSheet::changes($change['values'], $alias);
                        $row = AliasSheet::row($patch === [] ? $alias : $client->patchAlias($change['id'], $patch, $version));
                    }
                }

                $results[] = ['key' => $change['key'], 'row' => $row, 'error' => null];
            } catch (ApiException|InvalidArgumentException $e) {
                $results[] = ['key' => $change['key'], 'row' => null, 'error' => $e->getMessage()];
            }
        }

        if (array_any($results, fn (array $result): bool => $result['error'] === null)) {
            // The relay also hears of the changes, but may not be running
            SyncDirectory::dispatch($instance->id);
        }

        return $results;
    }
}
