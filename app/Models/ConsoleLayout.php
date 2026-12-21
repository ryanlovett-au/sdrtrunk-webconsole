<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The groups and cards that an operator chose for the console.
 *
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property list<int> $columns the width of each column, in cards
 * @property list<array{id: string, name: string, column: int, cards: list<string>}> $groups cards are talkgroup ids
 */
class ConsoleLayout extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'columns', 'groups'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['columns' => 'array', 'groups' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
