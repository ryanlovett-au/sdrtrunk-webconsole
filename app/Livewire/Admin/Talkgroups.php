<?php

namespace App\Livewire\Admin;

use App\Models\Instance;
use App\Models\Talkgroup;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Talkgroups')]
class Talkgroups extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $instance = '';

    /**
     * Every request to this component, including actions, requires the admin role.
     */
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Talkgroup>
     */
    #[Computed]
    public function talkgroups(): LengthAwarePaginator
    {
        return Talkgroup::query()
            ->current()
            ->with('instance')
            ->when($this->instance !== '', fn ($query) => $query->where('instance_id', $this->instance))
            ->when($this->search !== '', function ($query) {
                $query->where(fn ($query) => $query
                    ->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('alias_group', 'like', '%'.$this->search.'%')
                    ->orWhere('numbers', 'like', '%'.$this->search.'%'));
            })
            ->orderBy('alias_list')
            ->orderBy('name')
            ->paginate(50);
    }

    /**
     * @return Collection<int, Instance>
     */
    #[Computed]
    public function instances(): Collection
    {
        return Instance::query()->orderBy('name')->get();
    }
}
