<?php

namespace App\Filament\Resources\WhatsAppConnections\Pages;

use App\Domain\Connections\ConnectionCapability;
use App\Exceptions\WhatsAppConnectionException;
use App\Exceptions\WhatsAppEngineException;
use App\Filament\Resources\WhatsAppConnections\WhatsAppConnectionResource;
use App\Filament\Support\ConnectionLabels;
use App\Filament\Support\CopiesToClipboard;
use App\Services\Connections\ConnectionHealthProjector;
use App\Services\Connections\ConnectionPresenter;
use App\Services\Connections\ConnectionProvisioner;
use App\Services\Connections\ConnectionTestSender;
use App\Services\IntegrationPack;
use App\Support\PhoneNormalizer;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Throwable;

class ViewWhatsAppConnection extends ViewRecord
{
    protected static string $resource = WhatsAppConnectionResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->refreshRecord();
    }

    public function getSubheading(): ?string
    {
        $record = $this->getRecord();

        return collect([
            $record->clientApplication?->name,
            $record->typeEnum()->label(),
            ConnectionLabels::nextStep($record),
        ])->filter()->implode(' · ');
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Koneksi')
                ->schema([
                    TextEntry::make('name')->label('Nama'),
                    TextEntry::make('status')
                        ->label('Status')
                        ->badge()
                        ->color(fn (): string => $this->getRecord()->statusEnum()->color())
                        ->formatStateUsing(fn (): string => ConnectionLabels::status($this->getRecord()->statusEnum())),
                    TextEntry::make('type')
                        ->label('Jenis')
                        ->formatStateUsing(fn (): string => $this->getRecord()->typeEnum()->label()),
                    TextEntry::make('health.operational_status')
                        ->label('Operasional')
                        ->state(fn (): string => ConnectionLabels::operationalStatus(app(ConnectionHealthProjector::class)->summarize($this->getRecord())['operational_status'])),
                    TextEntry::make('recommended_action')
                        ->label('Langkah berikutnya')
                        ->formatStateUsing(fn (string $state): ?string => ConnectionLabels::recommendedAction($state, $this->getRecord()))
                        ->placeholder('Tidak ada'),
                    TextEntry::make('capabilities')
                        ->label('Kemampuan')
                        // An array state renders once per item; a single joined state renders once.
                        ->state(fn (): string => collect($this->getRecord()->capabilities ?? [])
                            ->map(fn (string $capability): string => ConnectionCapability::tryFrom($capability)?->label() ?? 'Kemampuan lainnya')
                            ->implode(', '))
                        ->placeholder('Tidak ada'),
                ])
                ->columns(2),
            Section::make('Autentikasi')
                ->visible(fn (): bool => $this->getRecord()->isManaged())
                ->schema([
                    TextEntry::make('challenge')
                        ->hiddenLabel()
                        ->state(function (): HtmlString {
                            $presentation = app(ConnectionPresenter::class)->toArray($this->getRecord(), true);

                            if (filled($presentation['qr'] ?? null)) {
                                return new HtmlString('<img src="'.e((string) $presentation['qr']).'" alt="QR WhatsApp" class="h-56 w-56 rounded-lg border" />');
                            }

                            if (filled($presentation['pairing_code'] ?? null)) {
                                return new HtmlString('<p class="font-mono text-2xl">'.e((string) $presentation['pairing_code']).'</p>');
                            }

                            return new HtmlString('<p class="text-sm text-gray-500">'.e(ConnectionLabels::recommendedAction($presentation['recommended_action'], $this->getRecord()) ?? 'Tidak ada tantangan autentikasi.').'</p>');
                        }),
                ]),
            Section::make('Kesehatan')
                ->schema([
                    TextEntry::make('last_success')
                        ->label('Kiriman terakhir berhasil')
                        ->state(fn (): string => app(ConnectionHealthProjector::class)->summarize($this->getRecord())['last_successful_send_at'] ?? 'Belum ada'),
                    TextEntry::make('failure_rate')
                        ->label('Rasio gagal terkini')
                        ->state(fn (): string => (string) app(ConnectionHealthProjector::class)->summarize($this->getRecord())['recent_failure_rate']),
                    TextEntry::make('sender')
                        ->label('Pengirim aktif')
                        ->state(function (): string {
                            $sender = app(ConnectionHealthProjector::class)->summarize($this->getRecord())['active_sender'] ?? null;

                            if (! is_array($sender)) {
                                return 'Belum dipilih';
                            }

                            return trim(($sender['name'] ?? '').' '.($sender['phone'] ?? ''));
                        }),
                ])
                ->columns(3),
            Section::make('Integrasi')
                ->schema([
                    TextEntry::make('integration')
                        ->hiddenLabel()
                        ->state(function (): HtmlString {
                            $application = $this->getRecord()->clientApplication;
                            $env = app(IntegrationPack::class)->envSnippet(
                                $application,
                                app(IntegrationPack::class)->hubUrl(),
                                'wgh_TOKEN_APLIKASI',
                            );

                            return new HtmlString(
                                '<pre class="overflow-x-auto rounded-lg bg-gray-950 p-4 text-xs text-gray-100">'.e($env).'</pre>'.
                                '<p class="mt-2 text-sm text-gray-500">Terbitkan token dari aplikasi klien, lalu kirim lewat POST /api/v2/connections/'.e($this->getRecord()->uuid).'/messages.</p>',
                            );
                        }),
                ]),
        ]);
    }

    private function canReconnect(): bool
    {
        $record = $this->getRecord();

        // A managed number restarts its own v2 engine session.
        if ($record->isManaged()) {
            return true;
        }

        $account = $record->providerAccount;

        return $account !== null && $account->supportsSessions() && $record->ownsProviderAccount($account);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reconnect')
                ->label('Hubungkan ulang')
                ->icon(Heroicon::OutlinedQrCode)
                ->visible(fn (): bool => $this->canReconnect())
                ->form(fn (): array => $this->usesPairing() ? [
                    TextInput::make('phone')
                        ->label('Nomor HP')
                        ->required()
                        ->stripCharacters([' ', "\t", "\n", "\r"])
                        ->rules(['regex:/^(\+[1-9][0-9]{7,14}|[0-9]{8,15})$/'])
                        ->validationMessages([
                            'required' => 'Nomor HP wajib diisi.',
                            'regex' => 'Nomor HP harus terdiri dari 8–15 digit; jika memakai +, kode negara tidak boleh diawali 0.',
                        ]),
                ] : [])
                ->fillForm(function (): array {
                    $session = $this->getRecord()->ownedEngineSession();
                    $phone = $session?->phone_number ?? $session?->pendingOperation?->payload['phone'] ?? null;

                    return ['phone' => filled($phone) ? '+'.ltrim($phone, '+') : null];
                })
                ->action(function (array $data): void {
                    if (! $this->canReconnect()) {
                        Notification::make()
                            ->title('Akun provider dikelola admin')
                            ->body('Hubungkan ulang sesi ini dari halaman perangkat WhatsApp.')
                            ->warning()
                            ->send();

                        return;
                    }

                    try {
                        $pairing = $this->usesPairing();
                        app(ConnectionProvisioner::class)->connect($this->getRecord(), $pairing ? [
                            'auth_method' => 'pairing',
                            'phone' => PhoneNormalizer::pairingInput($data['phone']),
                        ] : []);
                        Notification::make()
                            ->title('Koneksi diperbarui')
                            ->body($this->getRecord()->isManaged()
                                ? ($pairing
                                    ? 'Perintah start dikirim ke engine; kode pairing muncul setelah runner siap.'
                                    : 'Perintah start dikirim ke engine; QR muncul setelah runner siap.')
                                : null)
                            ->success()
                            ->send();
                    } catch (WhatsAppConnectionException|WhatsAppEngineException $exception) {
                        Notification::make()
                            ->title($exception->errorCode === 'capacity_exceeded'
                                ? 'Kuota nomor WhatsApp aplikasi ini sudah penuh'
                                : 'Gagal menghubungkan ulang')
                            ->body(ConnectionLabels::exceptionMessage($exception))
                            ->danger()
                            ->send();
                    }

                    $this->refreshRecord();
                }),
            Action::make('test')
                ->label('Kirim pesan uji')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->form([
                    TextInput::make('recipient')
                        ->label('Nomor tujuan')
                        ->required(),
                    TextInput::make('text')
                        ->label('Isi pesan')
                        ->default('Tes koneksi WAG Hub')
                        ->required(),
                ])
                ->visible(fn (): bool => $this->getRecord()->canAttemptSend())
                ->action(function (array $data): void {
                    $connection = $this->getRecord();

                    if (! $connection->canAttemptSend()) {
                        Notification::make()->title('Koneksi belum siap untuk uji kirim')->danger()->send();

                        return;
                    }

                    try {
                        $delivery = app(ConnectionTestSender::class)->send(
                            $connection,
                            (string) $data['recipient'],
                            (string) $data['text'],
                        );
                        Notification::make()
                            ->title($delivery->accepted() ? 'Uji kirim diterima' : 'Uji kirim gagal')
                            ->body($delivery->accepted()
                                ? null
                                : ConnectionLabels::errorMessage($delivery->error['code'] ?? null))
                            ->{$delivery->accepted() ? 'success' : 'danger'}()
                            ->send();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Uji kirim gagal')->body(ConnectionLabels::exceptionMessage($exception))->danger()->send();
                    }

                    $this->refreshRecord();
                }),
            Action::make('copyEnv')
                ->label('Salin WAG_URL')
                ->icon(Heroicon::OutlinedClipboard)
                ->extraAttributes(fn (): array => [
                    'x-on:click' => CopiesToClipboard::alpine(
                        app(IntegrationPack::class)->hubUrl(),
                        'WAG_URL disalin.',
                    ),
                ]),
        ];
    }

    private function usesPairing(): bool
    {
        return $this->getRecord()->isManaged()
            && ($this->getRecord()->setup_state['auth_method'] ?? null) === 'pairing';
    }

    private function refreshRecord(): void
    {
        $this->record = WhatsAppConnectionResource::refresh($this->getRecord());
    }
}
