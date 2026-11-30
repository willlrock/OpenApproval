<?php

namespace App\Console\Commands;

use App\Models\Project;
use Illuminate\Console\Command;

class CheckProjectNames extends Command
{
    protected $signature = 'projects:name-check';

    protected $description = 'Report project IDs with equivalent names, including archived projects';

    public function handle(): int
    {
        $groups = [];
        foreach (Project::query()->select(['id', 'name'])->orderBy('id')->cursor() as $project) {
            $groups[Project::normalizeName($project->name)][] = $project->id;
        }

        $duplicates = array_filter($groups, fn (array $ids) => count($ids) > 1);
        foreach ($duplicates as $ids) {
            $this->error('Duplicate project IDs: '.implode(', ', $ids));
        }
        if ($duplicates !== []) {
            return self::FAILURE;
        }

        $this->info('Project names are unique.');

        return self::SUCCESS;
    }
}
