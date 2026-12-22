<?php

namespace App\Livewire\Admin;

use App\Actions\Instances\ImportConfiguration as ImportConfigurationAction;
use App\Models\Instance;
use App\Sdrtrunk\ApiClient;
use App\Sdrtrunk\ApiException;
use App\Sdrtrunk\ConfigurationExport;
use App\Sdrtrunk\InvalidExportException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

#[Title('Import configuration')]
class ImportConfiguration extends Component
{
    use WithFileUploads;

    #[Locked]
    public Instance $instance;

    /** @var TemporaryUploadedFile|null */
    public $file = null;

    /** The playlist in the file to import */
    public string $playlist = '';

    /** The playlist's name in sdrtrunk */
    public string $name = '';

    public bool $withTuners = true;

    public bool $withLayout = true;

    /** Has to be chosen for a playlist that runs programs on the radio machine */
    public bool $allowScripts = false;

    /** Used for one import and never stored */
    public string $token = '';

    #[Locked]
    public ?string $importError = null;

    /** @var list<array{status: string, text: string}>|null */
    #[Locked]
    public ?array $steps = null;

    /**
     * Every request to this component, including actions, requires the admin role.
     */
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function mount(Instance $instance): void
    {
        abort_unless($instance->enabled, 404);
    }

    public function updatedFile(): void
    {
        $this->resetValidation();
        $this->reset('playlist', 'name', 'withTuners', 'withLayout', 'allowScripts', 'importError', 'steps');
        $this->validate(['file' => ['required', 'file', 'max:12288']]);

        try {
            $export = $this->readFile();
        } catch (InvalidExportException $e) {
            $this->removeFile();
            $this->addError('file', $e->getMessage());

            return;
        }

        $this->playlist = $export->current ?? '';
        $this->updatedPlaylist();
    }

    public function updatedPlaylist(): void
    {
        // The other sdrtrunk usually has a playlist with the same name, such as "default"
        $this->name = trim($this->playlist.' '.now()->toDateString());
        $this->allowScripts = false;
    }

    /**
     * What is in the uploaded file.
     */
    #[Computed]
    public function export(): ?ConfigurationExport
    {
        try {
            return $this->readFile();
        } catch (InvalidExportException) {
            return null;
        }
    }

    /**
     * Whether the admin token would cross the network unencrypted, unless the link itself is.
     */
    #[Computed]
    public function sendsTokenUnencrypted(): bool
    {
        $parts = parse_url($this->instance->url);

        return ($parts['scheme'] ?? '') === 'http' && ! in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]'], true);
    }

    public function import(ImportConfigurationAction $action): void
    {
        $this->token = trim($this->token);
        $this->name = trim($this->name);
        $this->importError = null;

        $export = $this->export();

        if ($export === null) {
            $this->addError('file', __('Choose the file again.'));

            return;
        }

        $this->validate([
            'playlist' => ['required', Rule::in(array_map(strval(...), array_keys($export->playlists)))],
            // The name is part of an address in sdrtrunk's API, which refuses some characters there
            'name' => ['required', 'string', 'max:100', 'regex:/^[\pL\pN ._()+,-]+$/u'],
            'token' => ['required', 'string', 'max:1000'],
        ], [
            'name.regex' => __('Use only letters, numbers, spaces and . _ ( ) + , -'),
        ]);

        $playlist = $export->playlists[$this->playlist];

        if ($playlist->scripts > 0) {
            $this->validate(['allowScripts' => ['accepted']], ['allowScripts.accepted' => __('Confirm that you trust these programs.')]);
        }

        try {
            $this->steps = $action->import(
                $this->instance,
                new ApiClient($this->instance->url, $this->token),
                $playlist,
                $this->name,
                $this->withTuners ? $export->tuners : [],
                $this->withLayout && $playlist->layout !== [],
            );
        } catch (ApiException $e) {
            $this->importError = $e->getMessage();

            return;
        } finally {
            $this->reset('token');
        }

        $this->removeFile();
    }

    /**
     * @throws InvalidExportException
     */
    private function readFile(): ?ConfigurationExport
    {
        return $this->file instanceof TemporaryUploadedFile ? ConfigurationExport::fromFile($this->file->getRealPath()) : null;
    }

    /**
     * The file can hold the passwords of streaming services, so it is removed as soon as it was
     * imported. A file that isn't imported in the end is removed by uploads:clean.
     */
    private function removeFile(): void
    {
        if ($this->file instanceof TemporaryUploadedFile) {
            $this->file->delete();
        }

        $this->reset('file');
        unset($this->export);
    }
}
