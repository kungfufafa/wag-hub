<?php

namespace App\Filament\Resources\ClientApplications\Widgets;

use App\Models\ClientApplication;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Livewire\Attributes\On;

class ClientApplicationStats extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    #[On('client-applications-updated')]
    public function refreshStats(): void {}

    protected function getStats(): array
    {
        $total = ClientApplication::query()->count();
        $active = ClientApplication::query()->where('is_active', true)->count();

        return [
            Stat::make('Aplikasi', $total)
                ->color('gray'),
            Stat::make('Aktif', $active)
                ->color('success'),
            Stat::make('Nonaktif', $total - $active)
                ->color('warning'),
        ];
    }
}
