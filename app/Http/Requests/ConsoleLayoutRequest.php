<?php

namespace App\Http\Requests;

use App\Models\Talkgroup;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ConsoleLayoutRequest extends FormRequest
{
    private const int MAX_CARDS = 10000;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'columns' => ['present', 'list', 'max:20'],
            'columns.*' => ['integer', 'between:1,6'],
            'groups' => ['present', 'list', 'max:100'],
            'groups.*.id' => ['required', 'string', 'max:255', 'distinct'],
            'groups.*.name' => ['required', 'string', 'max:60'],
            'groups.*.column' => ['required', 'integer', 'min:0'],
            'groups.*.cards' => ['present', 'list', 'max:5000'],
        ];
    }

    /**
     * The limit on each group would still let through half a million cards.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $cards = array_sum(array_map(fn (mixed $group): int => is_array($group) && is_array($group['cards'] ?? null) ? count($group['cards']) : 0, $this->array('groups')));

            if ($cards > self::MAX_CARDS) {
                $validator->errors()->add('groups', __('A layout can have at most :count cards.', ['count' => self::MAX_CARDS]));
            }
        }];
    }

    /**
     * The layout to store. Talkgroups that don't exist are left out, and so is a second card for the same one.
     *
     * @return array{name: string, columns: array<array-key, int>, groups: list<array{id: string, name: string, column: int, cards: list<string>}>}
     */
    public function layout(): array
    {
        $wanted = $this->collect('groups')->pluck('cards')->flatten()->filter(fn (mixed $id): bool => Str::isUuid($id))->unique();
        $available = $wanted->chunk(1000)
            ->flatMap(fn (Collection $ids): array => Talkgroup::query()->whereKey($ids->values()->all())->pluck('id')->all())
            ->flip()
            ->all();
        $columns = array_map(intval(...), $this->array('columns'));
        $groups = [];

        foreach ($this->array('groups') as $group) {
            $cards = [];

            foreach ($group['cards'] as $id) {
                if (is_string($id) && isset($available[$id])) {
                    $cards[] = $id;
                    unset($available[$id]);
                }
            }

            $groups[] = [
                'id' => (string) $group['id'],
                'name' => (string) $group['name'],
                'column' => max(0, min((int) $group['column'], count($columns) - 1)),
                'cards' => $cards,
            ];
        }

        return ['name' => $this->string('name')->toString(), 'columns' => $columns, 'groups' => $groups];
    }
}
