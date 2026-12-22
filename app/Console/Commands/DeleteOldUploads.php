<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

class DeleteOldUploads extends Command
{
    protected $signature = 'uploads:clean';

    protected $description = 'Delete uploaded files that were left behind, such as a configuration that was not imported in the end';

    /** Long enough to fill in the form that a file was uploaded for */
    private const int KEPT_SECONDS = 3600;

    public function handle(): int
    {
        $storage = FileUploadConfiguration::storage();

        foreach ($storage->files(FileUploadConfiguration::path()) as $file) {
            if ($storage->lastModified($file) < now()->getTimestamp() - self::KEPT_SECONDS) {
                $storage->delete($file);
            }
        }

        return self::SUCCESS;
    }
}
