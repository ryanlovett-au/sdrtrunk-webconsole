<?php

namespace App\Http\Requests;

use App\Models\Talkgroup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ConsoleLayoutRequest extends FormRequest
{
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
     * The layout to store. Talkgroups that don't exist are left out, and so is a second card for the same one.
     *
     * @return array{name: string, columns: array<array-key, int>, groups: list<array{id: string, name: string, column: int, cards: list<string>}>}
     */
    public function layout(): array
    {
        $wanted = $this->collect('groups')->pluck('cards')->flatten()->filter(fn (mixed $id): bool => is_string($id))->unique();
        $available = array_flip(Talkgroup::query()->whereKey($wanted->all())->pluck('id')->all());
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
