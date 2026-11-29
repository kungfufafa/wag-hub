<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\FlowBuilder;
use App\Models\BotGraph;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Tests\TestCase;

class FlowBuilderPageTest extends TestCase
{
    use DatabaseMigrations;

    public function test_flow_builder_page_renders(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $this->get('/panel/flow-builder')->assertOk();
    }

    public function test_empty_flow_name_has_an_inline_error_and_danger_notification(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(FlowBuilder::class)
            ->set('providerId', 1)
            ->set('graphName', '')
            ->set('definition', '{}')
            ->call('save')
            ->assertHasErrors(['graphName' => 'required'])
            ->assertSeeHtml('<p class="text-sm text-danger-600 dark:text-danger-400">Beri nama flow dulu.</p>')
            ->assertNotified(Notification::make()->title('Periksa pengaturan flow')
                ->body('Beri nama flow dulu.')->danger());

        $this->assertSame(0, BotGraph::query()->count());
    }
}
