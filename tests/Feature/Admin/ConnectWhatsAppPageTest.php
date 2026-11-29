<?php

namespace Tests\Feature\Admin;

use App\Domain\Connections\ConnectionCapability;
use App\Domain\Connections\ConnectionStatus;
use App\Exceptions\WhatsAppEngineException;
use App\Filament\Pages\ConnectWhatsApp;
use App\Filament\Resources\WhatsAppConnections\Pages\ListWhatsAppConnections;
use App\Filament\Resources\WhatsAppConnections\Pages\ViewWhatsAppConnection;
use App\Filament\Support\ConnectionLabels;
use App\Jobs\ProcessEngineOperation;
use App\Models\ApiCredential;
use App\Models\ClientApplication;
use App\Models\EngineIntegration;
use App\Models\EngineSession;
use App\Models\ProviderAccount;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\Connections\ConnectionPresenter;
use App\Services\Engine\SessionService;
use App\Services\IntegrationPack;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsGatewayFixtures;
use Tests\TestCase;

class ConnectWhatsAppPageTest extends TestCase
{
    use BuildsGatewayFixtures;
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create([
            'is_admin' => true,
            'is_active' => true,
        ]));

        config(['gateway.dispatch' => 'sync']);
        Http::preventStrayRequests();
    }

    public function test_the_application_query_parameter_resolves_strictly_by_uuid_or_numeric_id(): void
    {
        $first = ClientApplication::query()->create([
            'name' => 'Alpha',
            'slug' => 'alpha-web',
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);
        $second = ClientApplication::query()->create([
            'name' => 'Beta',
            'slug' => 'beta-web',
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);

        Livewire::withQueryParams(['application' => $second->uuid])
            ->test(ConnectWhatsApp::class)
            ->assertSet('applicationId', $second->getKey());

        Livewire::withQueryParams(['application' => (string) $second->getKey()])
            ->test(ConnectWhatsApp::class)
            ->assertSet('applicationId', $second->getKey());

        Livewire::withQueryParams(['application' => $first->getKey().'.0'])
            ->test(ConnectWhatsApp::class)
            ->assertSet('applicationId', null);

        Livewire::withQueryParams(['application' => $first->getKey().'abc'])
            ->test(ConnectWhatsApp::class)
            ->assertSet('applicationId', null);
    }

    public function test_a_second_wizard_connection_does_not_steal_the_default(): void
    {
        $application = ClientApplication::query()->create([
            'name' => 'HR',
            'slug' => 'hr-web',
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);

        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('name', 'Fonnte')
            ->set('type', 'provider_route')
            ->set('driver', 'fonnte')
            ->set('token', 'fonnte-one')
            ->call('createConnection')
            ->assertSet('step', 3);

        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('name', 'Cadangan')
            ->set('type', 'provider_route')
            ->set('driver', 'fonnte')
            ->set('token', 'fonnte-two')
            ->call('createConnection')
            ->assertSet('step', 3);

        $first = WhatsAppConnection::query()->where('name', 'Fonnte')->sole();
        $second = WhatsAppConnection::query()->where('name', 'Cadangan')->sole();

        $this->assertTrue((bool) $first->is_default);
        $this->assertFalse((bool) $second->is_default);
        $this->assertNotSame($first->routing_policy_id, $second->routing_policy_id);
        $this->assertSame(1, $first->routingPolicy->steps()->count());
        $this->assertSame(1, $second->routingPolicy->steps()->count());
    }

    public function test_wizard_test_send_uses_the_connection_send_path_and_copy_config_does_not_mint_again(): void
    {
        $application = ClientApplication::query()->create([
            'name' => 'HR',
            'slug' => 'hr-web',
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);
        ApiCredential::issue($application, 'Existing', app(IntegrationPack::class)->abilities());
        Http::fake([
            'https://api.fonnte.com/*' => Http::response(['status' => true, 'id' => 'fonnte-test']),
        ]);

        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('name', 'Fonnte')
            ->set('type', 'provider_route')
            ->set('driver', 'fonnte')
            ->set('token', 'fonnte-secret')
            ->call('createConnection')
            ->assertSet('step', 3)
            ->set('step', 4)
            ->set('testRecipient', '081234567890')
            ->set('testText', 'Tes koneksi WAG Hub')
            ->call('sendTest')
            ->assertSet('step', 5);

        $connection = WhatsAppConnection::query()->sole();
        $message = DB::table('gateway_messages')->sole();
        $this->assertSame($connection->id, $message->whatsapp_connection_id);
        $this->assertSame($connection->routing_policy_id, $message->routing_policy_id);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.fonnte.com'));

        $page->call('issueIntegration');
        $this->assertSame(1, $application->apiCredentials()->count());
        $this->assertStringContainsString('WAG_URL=', (string) $page->get('issuedEnv'));
        $this->assertStringContainsString('…', (string) $page->get('issuedEnv'));
    }

    public function test_wizard_blocks_test_send_while_a_managed_number_is_still_connecting(): void
    {
        Queue::fake();
        config([
            'gateway.engine.baileys_url' => 'http://runner.test',
            'gateway.engine.baileys_token' => 'private-runner-token',
        ]);
        $application = $this->application();

        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('name', 'Support')
            ->set('type', 'managed_number')
            ->set('mode', 'qr')
            ->call('createConnection')
            ->assertSet('step', 3);

        // The managed number is a v2 engine session; no legacy native account or route is created.
        $connection = WhatsAppConnection::query()->sole();
        $session = EngineSession::query()->sole();
        $this->assertSame($session->id, $connection->engine_session_id);
        $this->assertSame('RUNNING', $session->desired_state);
        $this->assertSame(0, ProviderAccount::query()->count());
        Queue::assertPushed(ProcessEngineOperation::class, 1);

        // A double click replays the same attempt instead of creating another session.
        $page->call('createConnection')->assertSet('connectionUuid', $connection->uuid);
        $this->assertSame(1, EngineSession::query()->count());

        $this->assertFalse($page->instance()->canSendTest());
        $page->set('testRecipient', '081234567890')->call('sendTest');
        $this->assertSame(0, DB::table('engine_messages')->count());
        $this->assertSame(0, DB::table('gateway_messages')->count());
    }

    public function test_wizard_shows_the_qr_from_the_engine_challenge(): void
    {
        Queue::fake();
        config([
            'gateway.engine.baileys_url' => 'http://runner.test',
            'gateway.engine.baileys_token' => 'private-runner-token',
        ]);
        $application = $this->application();
        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('type', 'managed_number')
            ->call('createConnection');
        $session = EngineSession::query()->sole();
        $session->pendingOperation()->update(['status' => 'completed']);
        $session->update(['status' => 'SCAN_QR_CODE', 'pending_operation_id' => null, 'observed_at' => now(), 'engine_available' => true]);
        Http::fake(['runner.test/sessions/*/auth/qr' => Http::response(['qr' => 'data:image/png;base64,challenge', 'generation' => $session->generation])]);

        $this->assertSame('data:image/png;base64,challenge', $page->instance()->presentation()['qr']);
        $page->call('$refresh')->assertSee('data:image/png;base64,challenge', false);
    }

    public function test_capacity_errors_are_shown_as_notifications(): void
    {
        Queue::fake();
        $application = $this->application();
        app(SessionService::class)->integration($application);
        EngineIntegration::query()->where('client_application_id', $application->getKey())->update(['configured_limit' => 0]);

        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('step', 2)
            ->set('type', 'managed_number')
            ->call('createConnection')
            ->assertNotified('Kuota nomor WhatsApp aplikasi ini sudah penuh')
            ->assertSet('step', 2);

        $this->assertSame(0, WhatsAppConnection::query()->count());
        $this->assertSame(0, EngineSession::query()->count());
    }

    public function test_admin_reconnect_reports_capacity_when_the_session_was_removed(): void
    {
        Queue::fake();
        $application = $this->application();
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('type', 'managed_number')
            ->call('createConnection');
        EngineSession::query()->sole()->delete();
        EngineIntegration::query()->where('client_application_id', $application->getKey())->update(['configured_limit' => 0]);

        Livewire::test(ViewWhatsAppConnection::class, ['record' => WhatsAppConnection::query()->sole()->getRouteKey()])
            ->assertActionVisible('reconnect')
            ->callAction('reconnect')
            ->assertNotified('Kuota nomor WhatsApp aplikasi ini sudah penuh');

        EngineIntegration::query()->where('client_application_id', $application->getKey())->update(['configured_limit' => 1]);

        Livewire::test(ViewWhatsAppConnection::class, ['record' => WhatsAppConnection::query()->sole()->getRouteKey()])
            ->callAction('reconnect')
            ->assertNotified(Notification::make()->title('Koneksi diperbarui')
                ->body('Perintah start dikirim ke engine; QR muncul setelah runner siap.')->success());
        $this->assertSame(EngineSession::query()->sole()->id, WhatsAppConnection::query()->sole()->engine_session_id);
    }

    public function test_pairing_reconnect_validates_and_prefills_the_phone_and_preserves_pairing(): void
    {
        Queue::fake();
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('type', 'managed_number')
            ->set('mode', 'pairing')
            ->set('phone', '6281234567890')
            ->call('createConnection');
        $connection = WhatsAppConnection::query()->sole();
        $session = EngineSession::query()->sole();
        $session->update(['phone_number' => '6281234567890']);
        $page = Livewire::test(ViewWhatsAppConnection::class, ['record' => $connection->getRouteKey()])
            ->mountAction('reconnect')
            ->assertActionDataSet(['phone' => '+6281234567890']);
        $operationCount = DB::table('engine_operations')->count();

        foreach (['' => 'required', 'abc' => 'regex', '1234567' => 'regex', '1234567890123456' => 'regex', '+081234567890' => 'regex', '+0 81234567890' => 'regex'] as $phone => $rule) {
            $page->setActionData(['phone' => (string) $phone])
                ->callMountedAction()
                ->assertHasFormErrors(['phone' => $rule]);
        }
        $this->assertSame($operationCount, DB::table('engine_operations')->count());

        $page->setActionData(['phone' => '+6281234567891'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertSee('Masukkan kode pairing di WhatsApp pada HP Anda.')
            ->assertNotified(Notification::make()->title('Koneksi diperbarui')
                ->body('Perintah start dikirim ke engine; kode pairing muncul setelah runner siap.')->success());
        $this->assertSame('pairing', $connection->fresh()->setup_state['auth_method']);
        $this->assertSame(['mode' => 'pairing', 'phone' => '6281234567891'], $session->fresh()->pendingOperation->payload);
    }

    #[DataProvider('pairingPhoneInputs')]
    public function test_pairing_reconnect_preserves_international_phone_numbers_in_the_runner_payload(string $input, string $expected): void
    {
        Queue::fake();
        config([
            'gateway.engine.baileys_url' => 'http://runner.test',
            'gateway.engine.baileys_token' => 'private-runner-token',
        ]);
        Http::fake(['runner.test/sessions/*/start' => Http::response(['status' => 'pairing'])]);
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('mode', 'pairing')
            ->set('phone', '+6281234567890')
            ->call('createConnection')->assertHasNoErrors();

        $connection = WhatsAppConnection::query()->sole();
        $session = EngineSession::query()->sole();
        $session->update(['phone_number' => $expected]);
        Livewire::test(ViewWhatsAppConnection::class, ['record' => $connection->getRouteKey()])
            ->mountAction('reconnect')
            ->assertActionDataSet(['phone' => '+'.$expected])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $this->assertSame(['mode' => 'pairing', 'phone' => $expected], $session->fresh()->pendingOperation->payload);

        Livewire::test(ViewWhatsAppConnection::class, ['record' => $connection->getRouteKey()])
            ->callAction('reconnect', data: ['phone' => $input])
            ->assertHasNoFormErrors()
            ->assertNotified(Notification::make()->title('Koneksi diperbarui')
                ->body('Perintah start dikirim ke engine; kode pairing muncul setelah runner siap.')->success());

        $operation = $session->fresh()->pendingOperation;
        (new ProcessEngineOperation($operation->id))->handle(app(SessionService::class));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/start')
            && $request['mode'] === 'pairing'
            && $request['phone'] === $expected);
        $this->assertSame('pairing', $connection->fresh()->setup_state['auth_method']);
        $this->assertSame('completed', $operation->fresh()->status);
    }

    public function test_connection_view_lists_each_capability_once(): void
    {
        Queue::fake();
        $application = $this->application();
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->getKey())
            ->set('type', 'managed_number')
            ->call('createConnection');
        $connection = WhatsAppConnection::query()->sole();
        $capabilities = collect($connection->capabilities)
            ->map(fn (string $capability): string => ConnectionCapability::from($capability)->label())
            ->implode(', ');
        $this->assertNotSame('', $capabilities);

        $html = Livewire::test(ViewWhatsAppConnection::class, ['record' => $connection->getRouteKey()])->html();

        $this->assertSame(1, substr_count($html, e($capabilities)));
    }

    public function test_pairing_rejects_invalid_phone_numbers_before_provisioning(): void
    {
        $application = $this->application();
        foreach (['', 'abc', '1234567', '1234567890123456', '12+34567890', '+081234567890', '+0 81234567890'] as $phone) {
            Livewire::test(ConnectWhatsApp::class)
                ->set('applicationId', $application->id)
                ->set('step', 2)
                ->set('mode', 'pairing')
                ->set('phone', $phone)
                ->call('createConnection')
                ->assertHasErrors(['phone'])
                ->assertSet('step', 2);
        }
        $this->assertSame(0, WhatsAppConnection::query()->count());
        $this->assertSame(0, EngineSession::query()->count());
    }

    public function test_pairing_plus_zero_errors_are_shown_in_indonesian(): void
    {
        Queue::fake();
        $application = $this->application();
        $message = 'Nomor HP harus terdiri dari 8–15 digit; jika memakai +, kode negara tidak boleh diawali 0.';
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->id)
            ->set('step', 2)
            ->set('mode', 'pairing')
            ->set('phone', '+081234567890')
            ->call('createConnection')
            ->assertHasErrors(['phone' => 'regex'])
            ->assertSee($message);

        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $application->id)
            ->set('mode', 'pairing')
            ->set('phone', '+6281234567890')
            ->call('createConnection')->assertHasNoErrors();
        $connection = WhatsAppConnection::query()->sole();
        Livewire::test(ViewWhatsAppConnection::class, ['record' => $connection->getRouteKey()])
            ->callAction('reconnect', data: ['phone' => '+081234567890'])
            ->assertHasFormErrors(['phone' => ['regex', $message]]);
    }

    #[DataProvider('pairingPhoneInputs')]
    public function test_pairing_phone_is_international_in_the_runner_payload(string $input, string $expected): void
    {
        Queue::fake();
        config([
            'gateway.engine.baileys_url' => 'http://runner.test',
            'gateway.engine.baileys_token' => 'private-runner-token',
        ]);
        Http::fake(['runner.test/sessions/*/start' => Http::response(['status' => 'pairing'])]);

        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('step', 2)
            ->set('mode', 'pairing')
            ->set('phone', $input)
            ->call('createConnection')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->call('createConnection')
            ->assertHasNoErrors()
            ->assertNotNotified('Pengaturan berubah: mulai percobaan baru');

        $this->assertSame(1, EngineSession::query()->count());

        $operation = EngineSession::query()->sole()->pendingOperation;
        (new ProcessEngineOperation($operation->id))->handle(app(SessionService::class));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/start')
            && $request['mode'] === 'pairing'
            && $request['phone'] === $expected);
        $this->assertSame('completed', $operation->fresh()->status);
    }

    public static function pairingPhoneInputs(): array
    {
        return [
            'Japan' => ['+81 9012345678', '819012345678'],
            'Vietnam' => ['+84 912345678', '84912345678'],
            'China' => ['+86 13123456789', '8613123456789'],
            'Indonesian local' => ['081234567890', '6281234567890'],
            'Indonesian bare mobile' => ['81234567890', '6281234567890'],
            'Indonesian international' => ['+6281234567890', '6281234567890'],
        ];
    }

    public function test_pairing_instructions_do_not_tell_the_user_to_scan_a_qr(): void
    {
        Queue::fake();
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('step', 2)
            ->set('mode', 'pairing')
            ->assertSee('Nomor HP')
            ->set('phone', '+6281234567890')
            ->call('createConnection')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSee('Masukkan kode pairing')
            ->assertDontSee('Pindai kode QR')
            ->assertSee('Menghubungkan');
    }

    public function test_blank_provider_credentials_do_not_create_connections(): void
    {
        $application = $this->application();
        foreach ([
            'fonnte' => ['token'],
            'waha' => ['baseUrl', 'token', 'session'],
            'gowa' => ['baseUrl', 'username', 'password'],
            'waba' => ['phoneNumberId', 'accessToken'],
        ] as $driver => $fields) {
            Livewire::test(ConnectWhatsApp::class)
                ->set('applicationId', $application->id)
                ->set('step', 2)
                ->set('type', 'provider_route')
                ->set('driver', $driver)
                ->set('session', '')
                ->call('createConnection')
                ->assertHasErrors($fields)
                ->assertSet('step', 2);
        }
        $this->assertSame(0, WhatsAppConnection::query()->count());
        $this->assertSame(0, ProviderAccount::query()->count());
    }

    public function test_provider_settings_can_be_corrected_on_the_same_connection(): void
    {
        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('type', 'provider_route')
            ->set('token', 'first-token')
            ->call('createConnection')
            ->assertSet('step', 3)
            ->assertSee('Ubah pengaturan');
        $connection = WhatsAppConnection::query()->sole();
        $accountId = $connection->provider_account_id;
        $page->call('editSettings')
            ->assertSet('step', 2)
            ->set('token', '')
            ->call('createConnection')
            ->assertHasErrors(['token'])
            ->assertSet('step', 2)
            ->set('token', 'corrected-token')
            ->call('createConnection')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSet('connectionUuid', $connection->uuid);
        $this->assertSame(1, WhatsAppConnection::query()->count());
        $this->assertSame(1, ProviderAccount::query()->count());
        $this->assertSame($accountId, $connection->fresh()->provider_account_id);
        $this->assertSame('corrected-token', $connection->fresh()->providerAccount->configuration['token']);
    }

    public function test_rejected_provider_endpoint_can_be_edited_without_a_new_record(): void
    {
        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('type', 'provider_route')
            ->set('driver', 'waha')
            ->set('baseUrl', 'http://127.0.0.1')
            ->set('token', 'secret')
            ->call('createConnection')
            ->assertSet('step', 3)
            ->assertSee('Perbaiki pengaturan provider.')
            ->assertDontSee('Fix provider settings');
        $connection = WhatsAppConnection::query()->sole();
        $page->call('editSettings')
            ->set('baseUrl', 'https://waha.example.com')
            ->call('createConnection')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSet('connectionUuid', $connection->uuid);
        $this->assertSame(1, WhatsAppConnection::query()->count());
        $this->assertNotNull($connection->fresh()->provider_account_id);
    }

    public function test_invalid_test_recipients_keep_the_specific_indonesian_error(): void
    {
        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('type', 'provider_route')
            ->set('token', 'secret')
            ->call('createConnection');
        WhatsAppConnection::query()->sole()->providerAccount->update(['health_status' => 'healthy']);

        foreach (['', 'abc'] as $recipient) {
            $page->set('step', 4)
                ->set('testRecipient', $recipient)
                ->call('sendTest')
                ->assertSet('step', 4)
                ->assertNotified(Notification::make()
                    ->title('Uji kirim gagal')
                    ->body('Nomor WhatsApp tidak valid.')
                    ->danger());
        }
        $this->assertSame(0, DB::table('gateway_messages')->count());
        Http::assertNothingSent();
    }

    public function test_exception_notifications_translate_known_errors_and_hide_unknown_raw_messages(): void
    {
        foreach ([
            ['capacity_exceeded', 'Kuota nomor WhatsApp aplikasi ini sudah penuh. Hapus nomor yang tidak digunakan atau hubungi administrator.'],
            ['idempotency_conflict', 'Pengaturan berbeda dari percobaan sebelumnya. Mulai percobaan baru melalui Koneksi lain.'],
            ['provider_configuration_invalid', 'Pengaturan provider belum lengkap atau tidak valid. Pilih Ubah pengaturan untuk memperbaikinya.'],
        ] as [$code, $expected]) {
            $this->assertSame($expected, ConnectionLabels::exceptionMessage(new WhatsAppEngineException('Raw English detail', 422, $code)));
        }
        $this->assertSame('Panjang nomor WhatsApp tidak valid.', ConnectionLabels::exceptionMessage(new \InvalidArgumentException('Panjang nomor WhatsApp tidak valid.')));
        foreach ([
            new \RuntimeException('Raw English exception'),
            new WhatsAppEngineException('Raw unknown error', 500, 'unknown'),
        ] as $exception) {
            $this->assertSame('Periksa pengaturan koneksi dan ketersediaan layanan, lalu coba lagi.', ConnectionLabels::exceptionMessage($exception));
        }
    }

    public function test_editing_locks_provider_identity_until_a_new_attempt(): void
    {
        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('type', 'provider_route')
            ->set('token', 'secret')
            ->call('createConnection')
            ->call('editSettings')
            ->assertSee('Jenis koneksi dan provider tidak dapat diubah.');
        $connection = WhatsAppConnection::query()->sole();
        $attemptKey = $page->get('attemptKey');
        $dom = new \DOMDocument;
        @$dom->loadHTML($page->html());
        $lockedControls = 0;
        foreach ($dom->getElementsByTagName('*') as $element) {
            if ($element->getAttribute('wire:model.live') === 'driver'
                || str_contains($element->getAttribute('wire:click'), "'type'")) {
                $this->assertTrue($element->hasAttribute('disabled'));
                $lockedControls++;
            }
        }
        $this->assertSame(3, $lockedControls);
        $page->set('type', 'managed_number')
            ->call('createConnection')
            ->assertHasErrors(['type'])
            ->assertSet('step', 2)
            ->set('type', 'provider_route')
            ->set('driver', 'waba')
            ->set('phoneNumberId', '123')
            ->set('accessToken', 'secret')
            ->call('createConnection')
            ->assertHasErrors(['driver'])
            ->assertSet('step', 2);
        $this->assertSame('fonnte', $connection->fresh()->providerAccount->driver);
        $page->call('startNewAttempt')
            ->assertSet('connectionUuid', null)
            ->assertHasNoErrors()
            ->assertDontSee('Jenis koneksi dan provider tidak dapat diubah.')
            ->call('createConnection')
            ->assertHasNoErrors()
            ->assertSet('step', 3);
        $this->assertNotSame($attemptKey, $page->get('attemptKey'));
        $this->assertNotSame($connection->uuid, $page->get('connectionUuid'));
        $this->assertSame(2, WhatsAppConnection::query()->count());
    }

    public function test_provider_setup_after_pairing_and_driver_cycling_ignores_stale_mode(): void
    {
        Queue::fake();
        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('step', 2)
            ->set('mode', 'pairing')
            ->set('phone', '+6281234567890')
            ->assertSeeHtml('wire:key="managed-settings"')
            ->assertSeeHtml('wire:key="managed-mode"')
            ->call('createConnection')
            ->assertSet('step', 3)
            ->call('startNewAttempt')
            ->assertSet('step', 2)
            ->assertSet('connectionUuid', null)
            ->assertSet('mode', 'qr')
            ->set('mode', 'pairing')
            ->set('type', 'provider_route')
            ->assertSet('mode', 'qr')
            ->assertSeeHtml('wire:key="provider-driver"')
            ->assertDontSeeHtml('wire:key="managed-mode"');

        foreach (['fonnte', 'waha', 'gowa', 'waba', 'waha'] as $driver) {
            $page->set('driver', $driver)
                ->assertSeeHtml('wire:key="provider-settings-'.$driver.'"');
        }

        $page->set('mode', 'waba')
            ->set('baseUrl', 'https://waha.example.com')
            ->set('session', 'default')
            ->set('token', 'secret')
            ->call('createConnection')
            ->assertHasNoErrors()
            ->assertSet('step', 3);

        $this->assertSame(2, WhatsAppConnection::query()->count());
        $this->assertSame('waha', WhatsAppConnection::query()->where('uuid', $page->get('connectionUuid'))->sole()->providerAccount->driver);
        $page->call('startNewAttempt')
            ->set('mode', 'waba')
            ->set('type', 'managed_number')
            ->assertSet('mode', 'qr')
            ->assertSeeHtml('wire:key="managed-mode"')
            ->assertDontSeeHtml('wire:key="provider-driver"');
    }

    public function test_validation_errors_without_inline_messages_are_shown_in_notifications(): void
    {
        $page = Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('step', 2)
            ->set('mode', 'waba')
            ->call('createConnection')
            ->assertSet('step', 2)
            ->assertHasErrors(['mode'])
            ->assertNotified(Notification::make()
                ->title('Periksa pengaturan koneksi')
                ->body('Pilihan Mode koneksi tidak valid.')
                ->danger());

        $page->set('type', 'provider_route')
            ->set('driver', 'unknown')
            ->call('createConnection')
            ->assertSet('step', 2)
            ->assertHasErrors(['driver'])
            ->assertNotified(Notification::make()
                ->title('Periksa pengaturan koneksi')
                ->body('Pilihan Provider tidak valid.')
                ->danger());
        $this->assertSame(0, WhatsAppConnection::query()->count());
    }

    public function test_failed_provider_actions_are_indonesian_in_the_list_and_detail_only(): void
    {
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('type', 'provider_route')
            ->set('driver', 'waha')
            ->set('baseUrl', 'http://127.0.0.1')
            ->set('token', 'secret')
            ->call('createConnection')
            ->assertSet('step', 3);
        $connection = WhatsAppConnection::query()->sole();
        Livewire::test(ListWhatsAppConnections::class)
            ->assertTableColumnFormattedStateSet('recommended_action', 'Perbaiki pengaturan provider.', $connection)
            ->assertTableColumnFormattedStateSet('status', 'Kesalahan', $connection);
        $view = Livewire::test(ViewWhatsAppConnection::class, ['record' => $connection->getRouteKey()])
            ->assertSee('Perbaiki pengaturan provider.')
            ->assertSee('Tidak tersedia');
        $this->assertStringNotContainsString('Fix provider settings', strip_tags($view->html()));
        $this->assertStringNotContainsString('setup_required', strip_tags($view->html()));
        $this->assertStringContainsString('Perbaiki pengaturan provider.', $view->instance()->getSubheading());

        $presentation = app(ConnectionPresenter::class)->toArray($connection);
        $this->assertSame('Fix provider settings', $presentation['recommended_action']);
        $this->assertSame('setup_required', $presentation['status']);
        $this->assertSame('down', $presentation['health']['operational_status']);
    }

    public function test_pairing_instructions_are_translated_in_the_connection_detail(): void
    {
        Queue::fake();
        Livewire::test(ConnectWhatsApp::class)
            ->set('applicationId', $this->application()->id)
            ->set('mode', 'pairing')
            ->set('phone', '+6281234567890')
            ->call('createConnection');
        $connection = WhatsAppConnection::query()->sole();
        Livewire::test(ViewWhatsAppConnection::class, ['record' => $connection->getRouteKey()])
            ->assertSee('Masukkan kode pairing di WhatsApp pada HP Anda.')
            ->assertSee('Menghubungkan')
            ->assertSee('Terganggu');
    }

    public function test_connection_labels_cover_actions_statuses_and_safe_fallbacks(): void
    {
        foreach ([
            'Enter pairing code' => 'Masukkan kode pairing di WhatsApp pada HP Anda.',
            'Scan QR' => 'Pindai kode QR melalui menu Perangkat tertaut di WhatsApp.',
            'Fix provider settings' => 'Perbaiki pengaturan provider.',
            'Fix credentials' => 'Perbaiki pengaturan provider.',
            'Reconnect' => 'Hubungkan kembali WhatsApp.',
            'Start WAG Hub runner' => 'Jalankan layanan WAG Hub runner.',
            'Provider temporarily unavailable' => 'Provider sementara tidak tersedia.',
            'Send a test message' => 'Kirim pesan uji untuk memeriksa koneksi.',
            'Unknown English action' => 'Periksa pengaturan koneksi.',
        ] as $action => $label) {
            $this->assertSame($label, ConnectionLabels::recommendedAction($action));
        }
        $this->assertNull(ConnectionLabels::recommendedAction(null));
        $this->assertNull(ConnectionLabels::recommendedAction(''));
        $this->assertSame('Kesalahan', ConnectionLabels::status(ConnectionStatus::Error));
        $this->assertSame('Siap', ConnectionLabels::operationalStatus('ready'));
        $this->assertSame('Terganggu', ConnectionLabels::operationalStatus('degraded'));
        $this->assertSame('Tidak tersedia', ConnectionLabels::operationalStatus('down'));
        $this->assertSame('Belum diketahui', ConnectionLabels::operationalStatus('unknown'));
        $this->assertSame('Tidak ada provider yang menerima pesan. Periksa koneksi lalu coba lagi.', ConnectionLabels::errorMessage('providers_failed'));
    }

    private function application(): ClientApplication
    {
        return ClientApplication::query()->create([
            'name' => 'HR',
            'slug' => 'hr-web',
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);
    }
}
