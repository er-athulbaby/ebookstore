<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Crypt;
use Razorpay\Api\Api;
use UnitEnum;

/** Razorpay on/off, test vs live mode and both key pairs. Applied on every request by App\Support\SiteSettings. */
class PaymentSettings extends Page
{
    use \App\Filament\Concerns\RequiresAdminSection;

    protected static string $adminSection = 'payments';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationLabel = 'Payments';

    protected static ?string $title = 'Payments';

    protected static ?int $navigationSort = 12;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    private const SECRETS = ['razorpay_test_secret', 'razorpay_live_secret', 'razorpay_webhook_secret'];

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'razorpay_enabled' => (bool) config('redcherry.razorpay_enabled'),
            'razorpay_mode' => Setting::get('razorpay_mode', 'test'),
            'razorpay_test_key' => Setting::get('razorpay_test_key') ?? (str_starts_with((string) config('services.razorpay.key'), 'rzp_test_') ? config('services.razorpay.key') : null),
            'razorpay_live_key' => Setting::get('razorpay_live_key') ?? (str_starts_with((string) config('services.razorpay.key'), 'rzp_live_') ? config('services.razorpay.key') : null),
            'cod_enabled' => (bool) config('redcherry.cod_enabled'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $secretField = fn (string $name, string $label) => TextInput::make($name)->label($label)->password()->revealable()
            ->placeholder(fn () => Setting::get($name) ? 'Saved — leave blank to keep' : '')
            ->dehydrated(fn ($state) => filled($state));

        return $schema->statePath('data')->components([
            Section::make('Razorpay')
                ->description('Cards, UPI, netbanking and wallets. When switched off, card/UPI disappears from checkout.')
                ->columns(2)
                ->components([
                    Toggle::make('razorpay_enabled')->label('Accept online payments (Razorpay)')->inline(false)->live(),
                    Radio::make('razorpay_mode')->label('Mode')->inline()->required()->live()
                        ->options(['test' => 'Test (no real money)', 'live' => 'Live (real payments)'])
                        ->helperText('Use Test with the test keys to try the checkout, then switch to Live.'),
                ]),
            Section::make('Cash on Delivery')
                ->description('Customers pay in cash when printed books are delivered. eBooks and gift cards always need online payment.')
                ->components([
                    Toggle::make('cod_enabled')->label('Offer Cash on Delivery')->inline(false),
                ]),
            Section::make('Test keys')
                ->description('Razorpay Dashboard → switch to Test Mode → Account & Settings → API Keys.')
                ->columns(2)
                ->components([
                    TextInput::make('razorpay_test_key')->label('Key ID')->placeholder('rzp_test_…')
                        ->rule('nullable')->regex('/^rzp_test_\w+$/')
                        ->validationMessages(['regex' => 'Test key IDs start with rzp_test_'])
                        ->required(fn (Get $get) => $get('razorpay_enabled') && $get('razorpay_mode') === 'test'),
                    $secretField('razorpay_test_secret', 'Key secret')
                        ->required(fn (Get $get) => $get('razorpay_enabled') && $get('razorpay_mode') === 'test' && ! Setting::get('razorpay_test_secret')),
                ]),
            Section::make('Live keys')
                ->description('Razorpay Dashboard → Live Mode → Account & Settings → API Keys. Only after your Razorpay account is activated.')
                ->columns(2)
                ->components([
                    TextInput::make('razorpay_live_key')->label('Key ID')->placeholder('rzp_live_…')
                        ->rule('nullable')->regex('/^rzp_live_\w+$/')
                        ->validationMessages(['regex' => 'Live key IDs start with rzp_live_'])
                        ->required(fn (Get $get) => $get('razorpay_enabled') && $get('razorpay_mode') === 'live'),
                    $secretField('razorpay_live_secret', 'Key secret')
                        ->required(fn (Get $get) => $get('razorpay_enabled') && $get('razorpay_mode') === 'live' && ! Setting::get('razorpay_live_secret')),
                ]),
            Section::make('Webhook (recommended)')
                ->description(fn () => 'Confirms payments even if a customer closes the tab right after paying. In Razorpay → Webhooks, add '.route('webhooks.razorpay').' with the event payment.captured, and paste the same secret here.')
                ->components([
                    $secretField('razorpay_webhook_secret', 'Webhook secret'),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save')->submit('save')])]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testConnection')
                ->label('Test keys')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->modalDescription('Checks the saved keys for the selected mode with Razorpay (save first if you changed them).')
                ->requiresConfirmation()
                ->action(function () {
                    $key = config('services.razorpay.key');
                    try {
                        abort_unless($key && config('services.razorpay.secret'), 422, 'No key ID / secret saved for this mode yet.');
                        (new Api($key, config('services.razorpay.secret')))->order->all(['count' => 1]);
                        Notification::make()->success()->title('Razorpay accepted the '.(config('redcherry.razorpay_mode', 'test')).' keys')->body('Key ID '.$key)->send();
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('Razorpay rejected the keys')->body($e->getMessage())->persistent()->send();
                    }
                }),
        ];
    }

    public function save(): void
    {
        $state = $this->form->getState();

        $values = [
            'razorpay_enabled' => ! empty($state['razorpay_enabled']) ? '1' : '0',
            'razorpay_mode' => $state['razorpay_mode'] === 'live' ? 'live' : 'test',
            'razorpay_test_key' => $state['razorpay_test_key'] ?: null,
            'razorpay_live_key' => $state['razorpay_live_key'] ?: null,
            'cod_enabled' => ! empty($state['cod_enabled']) ? '1' : '0',
        ];
        foreach (self::SECRETS as $secret) {
            if (filled($state[$secret] ?? null)) {
                $values[$secret] = Crypt::encryptString(trim($state[$secret])); // never stored in plain text
            }
        }

        Setting::put($values);

        Notification::make()->success()->title('Payment settings saved')
            ->body(collect([
                $values['razorpay_enabled'] === '1' ? 'Razorpay on ('.strtoupper($values['razorpay_mode']).')' : 'Razorpay off',
                $values['cod_enabled'] === '1' ? 'Cash on Delivery on' : 'Cash on Delivery off',
            ])->implode(' · ').($values['razorpay_enabled'] !== '1' && $values['cod_enabled'] !== '1' ? ' — customers can only pay with wallet balance.' : ''))
            ->send();
    }
}
