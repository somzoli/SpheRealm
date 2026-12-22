<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdActions;
use App\Filament\Support\DirectoryTree;
use App\Mail\ReportMail;
use App\Models\Agent;
use App\Models\Client;
use App\Models\Settings as SettingsModel;
use App\Services\ActiveDirectory;
use App\Services\AgentPackages;
use App\Services\Agents;
use App\Services\AndroidBuilder;
use App\Services\AppSettings;
use App\Services\RemoteAccess;
use App\Services\Report;
use chillerlan\QRCode\QRCode;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LdapRecord\Connection;
use RuntimeException;
use Throwable;

/**
 * @property-read Schema $form
 */
class Settings extends Page
{
    private const LOG_CHANNELS = [
        'single' => 'One file (storage/logs/laravel.log)',
        'daily' => 'A new file every day',
        'syslog' => 'System log (syslog)',
        'errorlog' => 'PHP error log',
        'stderr' => 'Standard error (containers)',
    ];

    private const LOG_LEVELS = [
        'debug' => 'Debug: everything',
        'info' => 'Info: changes made in the panel too',
        'notice' => 'Notice',
        'warning' => 'Warning',
        'error' => 'Error',
        'critical' => 'Critical',
        'alert' => 'Alert',
        'emergency' => 'Emergency: only when nothing works',
    ];

    private const RDP_KEYBOARDS = [
        'cs-cz-qwertz' => 'Czech', 'da-dk-qwerty' => 'Danish', 'en-gb-qwerty' => 'English (UK)', 'en-us-qwerty' => 'English (US)',
        'fr-be-azerty' => 'French (Belgium)', 'fr-fr-azerty' => 'French', 'fr-ch-qwertz' => 'French (Switzerland)',
        'de-de-qwertz' => 'German', 'de-ch-qwertz' => 'German (Switzerland)', 'hu-hu-qwertz' => 'Hungarian',
        'it-it-qwerty' => 'Italian', 'ja-jp-qwerty' => 'Japanese', 'no-no-qwerty' => 'Norwegian', 'pl-pl-qwerty' => 'Polish',
        'pt-br-qwerty' => 'Portuguese (Brazil)', 'pt-pt-qwerty' => 'Portuguese', 'ro-ro-qwerty' => 'Romanian',
        'es-es-qwerty' => 'Spanish', 'es-latam-qwerty' => 'Spanish (Latin America)', 'sv-se-qwerty' => 'Swedish',
        'tr-tr-qwerty' => 'Turkish', 'failsafe' => 'Other (Unicode events)',
    ];

    protected static string | \BackedEnum | null $navigationIcon = 'solar-settings-bold';

    protected static string | \UnitEnum | null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'settings';

    protected Width | string | null $maxContentWidth = Width::FiveExtraLarge;

    /** @var array<string, mixed> | null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        // "View:Settings" is the permission Shield generates for this page.
        return AdActions::canManage() || (bool) auth()->user()?->can('View:Settings');
    }

    public function boot(): void
    {
        // Livewire updates do not pass through the page's mount time check.
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->fillForm();
    }

    private function settings(): AppSettings
    {
        return app(AppSettings::class);
    }

    private function fillForm(): void
    {
        $values = $this->settings()->current();
        $values['ldap_encryption'] = match (true) {
            $values['ldap_ssl'] => 'ssl',
            $values['ldap_tls'] => 'tls',
            default => 'none',
        };
        if ($values['log_channel'] === 'stack' && count($stack = config('logging.channels.stack.channels')) === 1) {
            $values['log_channel'] = $stack[0];
        }
        $this->form->fill($values);
    }

    // ------------------------------------------------------------------ Form

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(! AdActions::canManage())
            ->components([
                Tabs::make('settings')->persistTabInQueryString()->tabs([
                    Tab::make('Active Directory')->key('ldap', isInheritable: false)->icon('heroicon-o-server-stack')->schema($this->ldapSections()),
                    Tab::make('Email')->key('mail', isInheritable: false)->icon('heroicon-o-envelope')->schema($this->mailSections()),
                    Tab::make('Logging')->key('log', isInheritable: false)->icon('heroicon-o-document-text')->schema($this->logSections()),
                    Tab::make('Remote access')->key('remote', isInheritable: false)->icon('heroicon-o-computer-desktop')->schema($this->remoteSections()),
                    Tab::make('Agents')->key('agent', isInheritable: false)->icon('heroicon-o-cpu-chip')->schema($this->agentSections()),
                    Tab::make('Reporting')->key('report', isInheritable: false)->icon('heroicon-o-chart-bar')->schema($this->reportSections()),
                ]),
            ]);
    }

    private function ldapSections(): array
    {
        return [
            $this->section('Connection', 'The domain controllers the panel talks to.')
                ->headerActions([$this->testAction('testLdap', 'Test connection', fn () => $this->testLdap())])
                ->schema([
                    TagsInput::make('ldap_hosts')->label('Domain controllers')->required()->columnSpanFull()
                        ->splitKeys([',', ' '])
                        ->nestedRecursiveRules(['regex:/^[A-Za-z0-9.:_-]+$/'])
                        ->placeholder('Name or IP address, then Enter')
                        ->helperText('The next one is used when one does not answer.'),
                    Select::make('ldap_encryption')->label('Encryption')->required()->selectablePlaceholder(false)
                        ->options(['ssl' => 'LDAPS', 'tls' => 'StartTLS', 'none' => 'None'])
                        ->helperText('Passwords can only be set over an encrypted connection.')
                        ->live()
                        ->afterStateUpdated(function (string $state, Get $get, $set) {
                            if (in_array((int) $get('ldap_port'), [389, 636])) {
                                $set('ldap_port', $state === 'ssl' ? 636 : 389);
                            }
                        }),
                    $this->port('ldap_port'),
                    $this->seconds('ldap_timeout', 'Timeout'),
                    Toggle::make('ldap_sasl')->label('SASL bind')->inline(false),
                ]),
            $this->section('Account', 'Used to read and change the directory.')->schema([
                TextInput::make('ldap_username')->label('Username')->required()->maxLength(1024)->autocomplete('off')
                    ->helperText('DN or user principal name'),
                $this->secret('ldap_password', 'Password'),
                TextInput::make('ldap_base_dn')->label('Base DN')->required()->maxLength(1024)->columnSpanFull()
                    ->placeholder('DC=example,DC=com')
                    ->regex('/^\s*\w+\s*=.+/'),
            ]),
            $this->section('Import', 'Groups the import buttons work with.')->schema([
                TextInput::make('ldap_admin_users')->label('Admin users group DN')->maxLength(1024)->columnSpanFull()
                    ->suffixAction($this->pickGroupAction('ldap_admin_users'))
                    ->helperText('Members of this group are imported as users of the panel.'),
                TextInput::make('ldap_servers')->label('Computers group DN')->maxLength(1024)->columnSpanFull()
                    ->suffixAction($this->pickGroupAction('ldap_servers'))
                    ->helperText('Empty: every computer of the domain is imported.'),
            ]),
            $this->section('Cache', 'Listings are kept to make the panel faster.')->schema([
                $this->seconds('ldap_cache_ttl', 'Keep listings for', 0, 86400)->helperText('0 turns the cache off.'),
            ]),
        ];
    }

    /** Fills a field with the DN of a group picked in the directory. */
    private function pickGroupAction(string $field): Action
    {
        return Action::make("pick_$field")
            ->label('Pick from the directory')
            ->icon('heroicon-m-folder-open')
            ->visible(fn () => AdActions::canManage())
            ->modalWidth('2xl')
            ->modalDescription('Uses the saved connection.')
            ->modalSubmitActionLabel('Select')
            ->schema([DirectoryTree::make('group')->objects(['group'])->required()])
            ->action(fn (array $data, $set) => $set($field, $data['group']));
    }

    private function mailSections(): array
    {
        $smtp = fn (Get $get) => $get('mail_mailer') === 'smtp';

        return [
            $this->section('Delivery', 'How the panel sends email.')
                ->headerActions([$this->testMailAction()])
                ->schema([
                    Select::make('mail_mailer')->label('Send with')->required()->selectablePlaceholder(false)->live()
                        ->options($this->withCurrent([
                            'smtp' => 'SMTP server',
                            'sendmail' => 'Sendmail of this server',
                            'log' => 'Do not send, write to the log',
                        ], 'mail.default')),
                ]),
            $this->section('SMTP server')->visible($smtp)->schema([
                TextInput::make('mail_host')->label('Server')->required()->maxLength(255)->regex('/^[A-Za-z0-9.:_-]+$/'),
                $this->port('mail_port'),
                Select::make('mail_scheme')->label('Encryption')->required()->selectablePlaceholder(false)
                    ->options(['smtp' => 'STARTTLS, if the server offers it', 'smtps' => 'SSL/TLS (port 465)']),
                Toggle::make('mail_verify_peer')->label('Verify certificate')->columnSpanFull()
                    ->helperText('Turn off only for a trusted server with a self-signed certificate, or one issued for another name (for example when it is reached by IP address).'),
                TextInput::make('mail_username')->label('Username')->maxLength(255)->autocomplete('off')->columnStart(1)
                    ->helperText('Empty: no login'),
                $this->secret('mail_password', 'Password'),
            ]),
            $this->section('Sender')->schema([
                TextInput::make('mail_from_address')->label('Address')->email()->required()->maxLength(255),
                TextInput::make('mail_from_name')->label('Name')->maxLength(255),
            ]),
        ];
    }

    private function logSections(): array
    {
        return [
            $this->section('Log', 'What is written down, and where.')->schema([
                Select::make('log_level')->label('Level')->required()->selectablePlaceholder(false)->options(self::LOG_LEVELS)
                    ->helperText('Less important messages are not written.'),
                Select::make('log_channel')->label('Write to')->required()->selectablePlaceholder(false)->live()
                    ->options(function () {
                        $stack = config('logging.channels.stack.channels');

                        return config('logging.default') === 'stack' && count($stack) > 1
                            ? ['stack' => 'Several ('.implode(', ', $stack).')'] + self::LOG_CHANNELS
                            : self::LOG_CHANNELS;
                    }),
                TextInput::make('log_days')->label('Keep files for')->suffix('days')->integer()->required()
                    ->minValue(1)->maxValue(3650)
                    ->visible(fn (Get $get) => $get('log_channel') === 'daily'),
            ]),
            $this->section('Active Directory')->schema([
                Toggle::make('log_ldap')->label('Log directory operations')->columnSpanFull()
                    ->helperText('Every connection, login and change, with the level Info or Debug.'),
            ]),
        ];
    }

    private function remoteSections(): array
    {
        return [
            $this->section('Gateway', 'The program between the browser and guacd. Restart it after changing anything here.')
                ->key('gateway')
                ->headerActions([$this->remoteGuideAction(), $this->testAction('testRemote', 'Check', fn () => $this->testRemote())])
                ->schema([
                    $this->secret('remote_key', 'Gateway key')->columnSpanFull()
                        ->regex('/^[0-9a-fA-F]{64}$/')
                        ->validationMessages(['regex' => 'The key has to be 64 hexadecimal characters.'])
                        ->suffixAction(Action::make('generateKey')->label('Generate')->icon('heroicon-o-sparkles')
                            ->visible(fn () => AdActions::canManage())
                            ->action(fn ($set) => $set('remote_key', bin2hex(random_bytes(32))))),
                    TextInput::make('remote_url')->label('Address for browsers')->maxLength(255)->columnSpanFull()
                        ->regex('#^wss?://\S+$#')
                        ->validationMessages(['regex' => 'The address has to start with ws:// or wss://.'])
                        ->helperText('Empty: /remote-gateway on the host of the panel'),
                    $this->address('remote_gateway_host', 'Listens on')->helperText('127.0.0.1 behind a web server, 0.0.0.0 without one'),
                    $this->port('remote_gateway_port'),
                    $this->address('remote_guacd_host', 'guacd address'),
                    $this->port('remote_guacd_port', 'guacd port'),
                    $this->address('remote_tunnel_host', 'This server for guacd')
                        ->helperText('guacd connects here to reach computers with an agent. 127.0.0.1, or host.docker.internal with Docker Desktop'),
                ]),
            $this->section('Computers', 'How computers are found.')->schema([
                TextInput::make('dns_server')->label('DNS server')->ip()
                    ->helperText('Looks up the computers. Empty: the DNS server of this machine'),
                $this->seconds('remote_connect_timeout', 'Wait for an answer'),
            ]),
            $this->section('Windows (RDP)')->schema([
                Select::make('remote_rdp_keyboard')->label('Keyboard layout')->required()->searchable()
                    ->options($this->withCurrent(self::RDP_KEYBOARDS, 'remote.rdp_keyboard')),
                Toggle::make('remote_rdp_ignore_certificate')->label('Accept any certificate')->inline(false)
                    ->helperText('Needed when the computers use self-signed certificates.'),
            ]),
        ];
    }

    private function agentSections(): array
    {
        return [
            $this->section('Agents', 'A program on the computers and Android phones that connects to the panel on port 443. No port has to be open on them.')
                ->key('agents')
                ->headerActions([$this->connectPhoneAction(), $this->downloadAgentAction()])
                ->schema([
                    View::make('filament.settings.agents')->columnSpanFull()->viewData(fn () => ['agents' => Agent::with('client')->get()->sortBy('client.name')]),
                ]),
            $this->section('Connection', 'Put into the installers. Change the address only while the old one works too.')->schema([
                TextInput::make('agent_url')->label('Address of the panel for agents')->maxLength(255)->columnSpanFull()
                    ->regex('#^(https://[^\s/]+|http://(127\.0\.0\.1|localhost)(:\d+)?)/?$#')
                    ->validationMessages(['regex' => 'An https:// address is needed, without a path.'])
                    ->placeholder(fn () => request()->getSchemeAndHttpHost())
                    ->helperText('Empty: the address the panel is opened with'),
                Textarea::make('agent_ca')->label('Certificate to trust (PEM)')->rows(4)->columnSpanFull()
                    ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                        if (@openssl_x509_read($value) === false) {
                            $fail('This is not a PEM certificate.');
                        }
                    })
                    ->helperText('Only needed when the computers do not know who issued the certificate of the panel: an own authority, or a self-signed certificate.'),
                TextInput::make('agent_notice')->label('Notice on the computer')->maxLength(200)->columnSpanFull()
                    ->helperText('Shown on top of the screen while somebody is connected, with the name of the administrator. It cannot be turned off.'),
            ]),
            $this->section('Android app', 'Built and signed on this server, from android/ of this version of the panel.')
                ->key('android')
                ->headerActions([
                    Action::make('buildAndroid')->label('Build now')->icon('heroicon-o-wrench-screwdriver')->color('gray')
                        ->visible(fn () => AdActions::canManage())
                        ->disabled(fn (AndroidBuilder $builder) => $builder->problems() || in_array($builder->status()['state'] ?? null, ['queued', 'building']))
                        ->action(function (AndroidBuilder $builder) {
                            $builder->request();
                            Log::info('Android build requested', ['by' => auth()->user()->name]);
                            Notification::make()->title('The build starts within a minute')->body('It takes a few minutes, the first one longer.')->success()->send();
                        }),
                ])
                ->schema([
                    View::make('filament.settings.android')->columnSpanFull()->viewData(fn (AndroidBuilder $builder) => [
                        'builder' => $builder, 'built' => $builder->built(), 'key' => $builder->key(), 'status' => $builder->status(),
                        'problems' => $builder->problems(), 'source' => $builder->sourceVersion(),
                    ]),
                ]),
            $this->section('Updates', 'Every agent brings its own Python, so nothing has to be installed on the computers.')
                ->key('agent-updates')
                ->headerActions([
                    $this->testAction('updateAgentPackages', 'Check for updates', function () {
                        set_time_limit(600);

                        return implode("\n", app(AgentPackages::class)->updateRuntimes());
                    })->icon('heroicon-o-arrow-path'),
                    Action::make('updateAgents')->label('Update the computers')->icon('heroicon-o-arrow-up-circle')->color('gray')
                        ->visible(fn () => AdActions::canManage())
                        ->requiresConfirmation()
                        ->modalDescription('Every connected agent that is not up to date starts again with the new version. Those in use wait for the end of the session.')
                        ->action(fn () => $this->updateAgents(Agent::all())),
                ])
                ->schema([
                    Select::make('agent_python')->label('Python of the agents')->required()->selectablePlaceholder(false)
                        ->options(array_combine(AgentPackages::PYTHONS, AgentPackages::PYTHONS)),
                    TextEntry::make('agent_version')->label('Agent')->state(fn () => app(AgentPackages::class)->agent()['version'])
                        ->helperText('Comes with the panel, deploy.sh brings the new one.'),
                    Toggle::make('agent_update_packages')->label('Update the agents on this server')->columnSpanFull()
                        ->helperText('Looks for a new Python every night. Needs the scheduler.'),
                    Toggle::make('agent_update_clients')->label('Update the agents of the computers')->columnSpanFull()
                        ->helperText('They look for a new version every hour, and go back to the old one if the new one cannot connect.'),
                    TextEntry::make('agent_pythons')->label('Stored on this server')->columnSpanFull()->listWithLineBreaks()
                        ->placeholder('Nothing yet, downloaded with the first installer')
                        ->state(fn () => collect(AgentPackages::labels())
                            ->map(fn (string $label, string $target) => [$label, app(AgentPackages::class)->python($target)['version'] ?? null])
                            ->filter(fn (array $item) => $item[1])->map(fn (array $item) => "$item[0]: Python $item[1]")->values()->all()),
                ]),
        ];
    }

    private function downloadAgentAction(): Action
    {
        return Action::make('downloadAgent')->label('Download agent')->icon('heroicon-o-arrow-down-tray')
            ->visible(fn () => AdActions::canManage())
            ->modalWidth('lg')
            ->modalDescription('The installer contains a key that adds computers to the panel, so treat it like a password.')
            ->modalSubmitActionLabel('Download')
            ->fillForm(['uses' => 1, 'days' => config('agent.enrollment_days')])
            ->schema([
                Select::make('target')->label('System')->required()->live()->options(AgentPackages::labels()),
                Select::make('client')->label('Computer')->searchable()->live()
                    ->options(fn (Get $get) => Client::orderBy('name')
                        ->when($get('target'), fn ($query, $target) => $query->where('type', Str::before($target, '-')))->pluck('name', 'id'))
                    ->helperText('Empty: recognized by its host name, or added as a new computer. Choosing it replaces its agent.'),
                TextInput::make('uses')->label('Number of computers')->integer()->required()->minValue(1)->maxValue(10000)
                    ->visible(fn (Get $get) => blank($get('client'))),
                TextInput::make('days')->label('Can be installed for')->suffix('days')->integer()->required()->minValue(1)->maxValue(365),
            ])
            ->action(function (array $data, Action $action, AgentPackages $packages) {
                $url = Agents::url();
                try {
                    $this->checkAgentConnection();
                    if (! $packages->python($data['target'])) {
                        set_time_limit(600);
                        $packages->updateRuntimes([$data['target']]);
                    }
                } catch (Throwable $e) {
                    Notification::make()->title('The installer cannot be made')->body(e($e->getMessage()))->danger()->persistent()->send();
                    $action->halt();
                }
                $ticket = Str::random(48);
                Cache::put("agents.installer.$ticket", [
                    'user' => auth()->id(), 'url' => $url, 'target' => $data['target'], 'client' => $data['client'] ?? null,
                    'uses' => (int) ($data['uses'] ?? 1), 'days' => (int) $data['days'],
                ], 60);
                $action->redirect(route('filament.admin.agent-installer', $ticket), navigate: false);
            });
    }

    /** @throws RuntimeException if an agent enrolled now could not connect */
    private function checkAgentConnection(): void
    {
        $url = Agents::url();
        if (! Agents::isSecure($url)) {
            throw new RuntimeException("Agents only use encrypted connections, but the address is $url. Set the https address of the panel, and save it.");
        }
        if (! app(RemoteAccess::class)->isConfigured()) {
            throw new RuntimeException('The gateway key is missing: generate one in Settings, Remote access.');
        }
    }

    private function connectPhoneAction(): Action
    {
        return Action::make('connectPhone')->label('Connect Android')->icon('heroicon-o-device-phone-mobile')->color('gray')
            ->visible(fn () => AdActions::canManage())
            ->modalWidth('lg')
            ->modalDescription('Makes a QR code that installs the agent on Android phones and tablets, and adds them to the panel.')
            ->modalSubmitActionLabel('Show the QR code')
            ->fillForm(['uses' => 1, 'days' => 1])
            ->schema([
                TextInput::make('uses')->label('Number of devices')->integer()->required()->minValue(1)->maxValue(10000),
                TextInput::make('days')->label('Can be used for')->suffix('days')->integer()->required()->minValue(1)->maxValue(365),
            ])
            ->action(function (array $data, Action $action, Agents $agents) {
                try {
                    $this->checkAgentConnection();
                } catch (RuntimeException $e) {
                    Notification::make()->title('The phone could not connect')->body(e($e->getMessage()))->danger()->persistent()->send();
                    $action->halt();
                }
                $token = $agents->createEnrollment(null, (int) $data['uses'], (int) $data['days']);
                Log::info('Agent QR code made', ['by' => auth()->user()->name, 'uses' => (int) $data['uses'], 'days' => (int) $data['days']]);
                $this->replaceMountedAction('phoneCode', ['token' => $token]);
            });
    }

    public function phoneCodeAction(): Action
    {
        return Action::make('phoneCode')
            ->visible(fn () => AdActions::canManage())
            ->modalHeading('Connect Android')
            ->modalWidth('lg')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn (array $arguments) => view('filament.settings.phone', [
                'url' => $url = Agents::appUrl($arguments['token'] ?? ''),
                'qr' => (new QRCode)->render($url),
                'stored' => (bool) app(AgentPackages::class)->android()['file'],
            ]));
    }

    /** Buttons of the list of agents. */
    public function updateAgent(string $id): void
    {
        abort_unless(AdActions::canManage(), 403);
        $this->updateAgents(Agent::whereKey($id)->get());
    }

    public function removeAgentAction(): Action
    {
        return Action::make('removeAgent')->label('Remove')->icon('heroicon-o-trash')->color('danger')->link()
            ->visible(fn () => AdActions::canManage())
            ->requiresConfirmation()
            ->modalHeading('Remove the agent')
            ->modalDescription('The agent cannot connect any more. The program stays on the computer, uninstall it there.')
            ->action(function (array $arguments, Agents $agents) {
                if ($agent = Agent::find($arguments['agent'] ?? null)) {
                    $agents->remove($agent);
                    Log::info('Agent removed', ['by' => auth()->user()->name, 'computer' => $agent->client->name]);
                    Notification::make()->title('Agent removed')->success()->send();
                }
            });
    }

    private function updateAgents(iterable $all): void
    {
        $agents = app(Agents::class);
        $told = $waiting = 0;
        foreach ($all as $agent) {
            if (! $agent->isMobile() && ! $agents->isCurrent($agent)) { // a phone installs the new app by hand
                $agents->requestUpdate($agent) ? $told++ : $waiting++;
            }
        }
        Notification::make()->title($told + $waiting ? 'The update was requested' : 'Every agent is up to date')
            ->body($told + $waiting ? "$told connected, $waiting will update when they connect" : null)->success()->send();
    }

    private function reportSections(): array
    {
        $is = fn (string $frequency) => fn (Get $get) => $get('report_frequency') === $frequency;

        return [
            $this->section('Summary report', 'An email with the totals of the directory, DNS, the computers and the users of the panel.')
                ->key('report-section')
                ->headerActions([
                    Action::make('previewReport')->label('Preview')->icon('heroicon-o-eye')->color('gray')
                        ->visible(fn () => AdActions::canManage())
                        ->modalHeading('Summary report')->modalWidth(Width::ThreeExtraLarge)
                        ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                        ->modalContent(fn () => view('filament.settings.report-preview', [
                            'html' => (new ReportMail(app(Report::class)->sections()))->render(),
                        ])),
                    $this->testAction('sendReport', 'Send now', function () {
                        Mail::forgetMailers();

                        return app(Report::class)->send();
                    })->icon('heroicon-o-paper-airplane')->requiresConfirmation()
                        ->modalDescription('The report is sent to every recipient of the form.'),
                ])
                ->schema([
                    Toggle::make('report_enabled')->label('Send regularly')->live()->columnSpanFull(),
                    TagsInput::make('report_recipients')->label('Recipients')->columnSpanFull()
                        ->splitKeys([',', ' ', 'Tab'])
                        ->nestedRecursiveRules(['email'])
                        ->required(fn (Get $get) => (bool) $get('report_enabled'))
                        ->placeholder('Email address, then Enter')
                        ->helperText('Everybody gets an own email.'),
                ]),
            $this->section('Schedule')->schema([
                Select::make('report_frequency')->label('How often')->required()->selectablePlaceholder(false)->live()
                    ->options(['daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month']),
                Select::make('report_weekday')->label('Day')->required()->selectablePlaceholder(false)->visible($is('weekly'))
                    ->options([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 0 => 'Sunday']),
                TextInput::make('report_monthday')->label('Day of the month')->integer()->required()->minValue(1)->maxValue(28)
                    ->visible($is('monthly')),
                TimePicker::make('report_time')->label('Time')->required()->seconds(false)->format('H:i')->columnStart(1),
                Select::make('report_timezone')->label('Time zone')->required()->searchable()
                    ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list())),
                TextEntry::make('report_last')->label('Last report')->placeholder('Not sent yet')
                    ->state(fn () => SettingsModel::where('option', 'report_last')->value('value')),
                TextEntry::make('report_scheduler')->label('Scheduler')->badge()
                    ->state(fn () => Report::isSchedulerRunning() ? 'Running' : 'Not running')
                    ->color(fn (string $state) => $state === 'Running' ? 'success' : 'danger')
                    ->helperText(fn () => Report::isSchedulerRunning() ? null : 'Nothing is sent without it. Install it on the server with '.base_path('install-services.sh').', or look at: systemctl status spherealm-scheduler'),
            ]),
        ];
    }

    private function section(string $heading, ?string $description = null): Section
    {
        return Section::make($heading)->description($description)->columns(2);
    }

    private function port(string $name, string $label = 'Port'): TextInput
    {
        return TextInput::make($name)->label($label)->integer()->required()->minValue(1)->maxValue(65535);
    }

    private function address(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->required()->maxLength(255)->regex('/^[A-Za-z0-9.:_-]+$/');
    }

    private function seconds(string $name, string $label, int $min = 1, int $max = 60): TextInput
    {
        return TextInput::make($name)->label($label)->suffix('seconds')->integer()->required()->minValue($min)->maxValue($max);
    }

    /** The stored value is never sent to the browser. */
    private function secret(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->password()->revealable()->maxLength(1024)->autocomplete('new-password')
            ->placeholder(fn () => $this->settings()->hasSecret($name) ? 'Saved' : 'Not set')
            ->helperText(fn () => $this->settings()->hasSecret($name) ? 'Leave empty to keep the saved one.' : null);
    }

    /** Keep a value that was set by hand selectable. */
    private function withCurrent(array $options, string $key): array
    {
        $current = config($key);

        return filled($current) ? $options + [$current => $current] : $options;
    }

    // --------------------------------------------------------------- Content

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Save')->submit('save')->keyBindings(['mod+s'])
                            ->visible(fn () => AdActions::canManage()),
                    ])->sticky(),
                ]),
        ]);
    }

    /** Validated values of the form as options. */
    private function values(): array
    {
        abort_unless(AdActions::canManage(), 403);
        $values = $this->form->getState();
        $encryption = Arr::pull($values, 'ldap_encryption');

        return [...$values, 'ldap_ssl' => $encryption === 'ssl', 'ldap_tls' => $encryption === 'tls'];
    }

    public function save(): void
    {
        $changed = $this->settings()->save($this->values());
        $this->fillForm(); // forget the secrets that were typed in

        Log::info('Settings changed', ['by' => auth()->user()->name, 'options' => $changed]);
        Notification::make()->title('Settings saved')->success()->send();

        if (preg_grep('/^ldap_(?!admin_users|servers)/', $changed)) {
            app(ActiveDirectory::class)->flush();
            $this->report('', fn () => $this->testLdap(), 'Saved, but the directory cannot be used');
        }
        if (array_intersect($changed, ['remote_key', 'remote_gateway_host', 'remote_gateway_port', 'remote_guacd_host', 'remote_guacd_port', 'remote_tunnel_host'])) {
            Notification::make()->title('Restart the remote access gateway')
                ->body('It reads its settings when it starts.')->warning()->persistent()->send();
        }
    }

    // ----------------------------------------------------------------- Tests

    /** Try the values of the form without saving them. */
    private function testAction(string $name, string $label, Closure $test): Action
    {
        return Action::make($name)->label($label)->icon('heroicon-o-signal')->color('gray')
            ->visible(fn () => AdActions::canManage())
            ->action(function () use ($label, $test) {
                $this->useForm();
                $this->report($label, $test, 'It does not work');
            });
    }

    private function testMailAction(): Action
    {
        return Action::make('testMail')->label('Send test email')->icon('heroicon-o-paper-airplane')->color('gray')
            ->visible(fn () => AdActions::canManage())
            ->modalWidth('md')
            ->modalSubmitActionLabel('Send')
            ->schema([
                TextInput::make('to')->label('Recipient')->email()->required()->default(fn () => auth()->user()->email),
            ])
            ->action(function (array $data) {
                $this->useForm();
                $this->report('Send test email', function () use ($data) {
                    Mail::forgetMailers();
                    Mail::raw('The email settings of '.config('app.name').' work.', fn ($message) => $message
                        ->to($data['to'])->subject(config('app.name').' test email'));

                    return config('mail.default') === 'log' ? 'Written to the log, not sent.' : 'Sent to '.$data['to'].'.';
                }, 'The email could not be sent');
            });
    }

    private function useForm(): void
    {
        $this->settings()->apply($this->settings()->complete($this->values()));
    }

    /** Tell the result of a test. Without a title only a failure is reported. */
    private function report(string $title, Closure $test, string $failure): void
    {
        try {
            $result = $test();
        } catch (Throwable $e) {
            Notification::make()->title($failure)->body(nl2br(e(ActiveDirectory::explain($e))))->danger()->persistent()->send();

            return;
        }
        if ($title !== '') {
            Notification::make()->title("$title: OK")->body(e($result))->success()->send();
        }
    }

    private function testLdap(): string
    {
        $config = config('ldap.connections.'.config('ldap.default'));
        $connection = new Connection($config);
        $connection->connect();
        if (! $connection->query()->find($config['base_dn'])) {
            throw new RuntimeException('The login works, but the base DN does not exist.');
        }

        return 'Connected to '.$connection->getLdapConnection()->getHost();
    }

    private function remoteGuideAction(): Action
    {
        return Action::make('remoteGuide')->label('Which port?')->icon('heroicon-o-question-mark-circle')->color('gray')
            ->slideOver()
            ->modalHeading('Ports of remote access')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn () => view('filament.settings.remote-guide', [
                'gateway' => (int) config('remote.gateway_port'),
                'guacd' => (int) config('remote.guacd_port'),
                'url' => self::gatewayUrl(),
            ]));
    }

    /** Address of the gateway for a plain request. */
    private static function gatewayUrl(): string
    {
        return preg_replace('/^ws/', 'http', config('remote.url') ?: 'ws'.(request()->isSecure() ? 's' : '').'://'.request()->getHttpHost().'/remote-gateway');
    }

    private function testRemote(): string
    {
        $remote = app(RemoteAccess::class);
        $problems = [];
        if (! $remote->isConfigured()) {
            $problems[] = 'The gateway key is missing.';
        }

        $host = config('remote.gateway_host');
        $host = $host === '0.0.0.0' ? '127.0.0.1' : $host;
        foreach (['The gateway' => [$host, config('remote.gateway_port')], 'guacd' => [config('remote.guacd_host'), config('remote.guacd_port')]] as $name => [$address, $port]) {
            if (! $remote->isReachable($address, (int) $port)) {
                $problems[] = "$name does not answer on $address:$port.";
            }
        }

        $url = self::gatewayUrl();
        try {
            $status = Http::timeout(5)->withoutVerifying()->withoutRedirecting()->get($url)->status();
            if ($status !== 426) { // the answer of the gateway to anything but a WebSocket
                $problems[] = "The web server does not forward $url to the gateway (HTTP $status).";
            }
        } catch (Throwable) {
            $problems[] = "$url cannot be reached from the server.";
        }
        if ($problems) {
            throw new RuntimeException(implode("\n", $problems));
        }

        return 'The gateway and guacd are running, and browsers can reach the gateway.';
    }
}
