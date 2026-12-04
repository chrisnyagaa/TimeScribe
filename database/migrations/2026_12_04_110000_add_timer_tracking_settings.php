<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('project.currentTask')) {
            $this->migrator->add('project.currentTask', null);
        }
        if (! $this->migrator->exists('general.timer_display')) {
            $this->migrator->add('general.timer_display', 'daily');
        }
    }

    public function down(): void
    {
        $this->migrator->delete('general.timer_display');
        $this->migrator->delete('project.currentTask');
    }
};
