<?php

declare(strict_types=1);

namespace App\Filament\Resources\Forms\Schemas;

use App\Models\Form;
use App\Rules\ValidWebhookUrl;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class FormForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Form Name')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('e.g. Portfolio Contact Form')
                    ->live(onBlur: true),
                Select::make('type')
                    ->label('Form Mode')
                    ->options([
                        'endpoint' => 'Mode 1: Headless Endpoint (HTML / Web3Forms Alternative)',
                        'wizard' => 'Mode 2: Multi-Step Wizard (Schema Branching)',
                    ])
                    ->default('endpoint')
                    ->required()
                    ->live(),
                TextInput::make('endpoint_url')
                    ->label('Your Live Form Endpoint')
                    ->formatStateUsing(function ($record) {
                        if (! $record) {
                            return 'Save form to generate unique endpoint URL';
                        }
                        $id = $record->access_key ?: $record->slug;

                        return url("/f/{$id}");
                    })
                    ->readOnly()
                    ->copyable()
                    ->dehydrated(false)
                    ->helperText('Copy this endpoint into your HTML <form action="..."> or fetch() request.')
                    ->visible(fn ($get) => $get('type') === 'endpoint'),
                TextInput::make('notification_email')
                    ->label('Notification Email(s)')
                    ->placeholder('e.g. you@company.com')
                    ->helperText(function (?Form $record): HtmlString|string {
                        if (! $record || $record->recipients->isEmpty()) {
                            return 'Comma-separated email addresses where form submissions will be forwarded. Recipients must verify their address before receiving notifications.';
                        }

                        $statuses = $record->recipients->map(function ($r) {
                            $badge = $r->isVerified()
                                ? '<span class="text-emerald-500 font-medium">✓ verified</span>'
                                : '<span class="text-amber-500 font-medium">⏳ pending confirmation</span>';

                            return e($r->email).' ('.$badge.')';
                        })->implode(' · ');

                        return new HtmlString(
                            'Recipient statuses: '.$statuses.'<br>Unverified addresses will receive a confirmation link.'
                        );
                    })
                    ->visible(fn ($get) => $get('type') === 'endpoint'),
                TextInput::make('redirect_url')
                    ->label('Custom Redirect URL')
                    ->placeholder('https://yourdomain.com/thanks')
                    ->helperText('Optional page to redirect visitors after HTML form submission.')
                    ->visible(fn ($get) => $get('type') === 'endpoint'),
                TextInput::make('allowed_domains')
                    ->label('Allowed Domain Origins (Spam & Hijack Protection)')
                    ->placeholder('e.g. yourdomain.com, *.yourdomain.com')
                    ->helperText('Optional comma-separated domains allowed to submit. Leave blank to accept from any origin. Also used to allow _next redirects to these domains.')
                    ->visible(fn ($get) => $get('type') === 'endpoint'),
                Select::make('captcha_provider')
                    ->label('Bot Protection (Captcha)')
                    ->options([
                        'turnstile' => 'Cloudflare Turnstile',
                        'hcaptcha' => 'hCaptcha',
                    ])
                    ->placeholder('None')
                    ->live()
                    ->helperText('Server-side token verification before accepting submissions.')
                    ->visible(fn ($get) => $get('type') === 'endpoint'),
                TextInput::make('captcha_site_key')
                    ->label('Captcha Site Key')
                    ->placeholder('e.g. 0x4AAAAAA...')
                    ->visible(fn ($get) => $get('type') === 'endpoint' && ! empty($get('captcha_provider'))),
                TextInput::make('captcha_secret')
                    ->label('Captcha Secret Key')
                    ->password()
                    ->revealable()
                    ->placeholder('e.g. 0x4AAAAAA...')
                    ->required(fn ($get) => ! empty($get('captcha_provider')))
                    ->helperText('Encrypted at rest. Never exposed to clients or APIs.')
                    ->visible(fn ($get) => $get('type') === 'endpoint' && ! empty($get('captcha_provider'))),
                Toggle::make('endpoint_secret_required')
                    ->label('Require server secret')
                    ->helperText('Reject endpoint submissions without a valid X-FlowForm-Secret header or _secret query parameter. Generate a server secret first.')
                    ->default(false)
                    ->disabled(fn (?Form $record): bool => ! $record?->hasEndpointSecret())
                    ->visible(fn ($get) => $get('type') === 'endpoint'),
                TextInput::make('webhook_url')
                    ->label('Outbound Webhook URL (Zapier, Make, n8n, Custom API)')
                    ->placeholder('https://api.yourdomain.com/webhooks/intake')
                    ->helperText('Optional endpoint where submission JSON will be pushed with automated exponential retries.')
                    ->rule(new ValidWebhookUrl),
                TextInput::make('webhook_secret')
                    ->label('Webhook HMAC Secret')
                    ->formatStateUsing(fn (?Form $record): ?string => $record?->webhook_secret)
                    ->placeholder('e.g. whsec_...')
                    ->password()
                    ->revealable()
                    ->helperText('Optional secret for validating the X-FlowForm-Signature SHA-256 header.'),
                Toggle::make('is_encrypted')
                    ->label('Field-Level AES-256 Encryption at Rest (HIPAA / GDPR Compliance)')
                    ->helperText('Encrypt submission payloads at rest. Decryption occurs only in memory when accessed by authorized owners.')
                    ->default(false),
                TextInput::make('access_key')
                    ->label('Unique Access Key')
                    ->readOnly()
                    ->copyable()
                    ->dehydrated(false)
                    ->visible(fn ($record) => ! empty($record?->access_key)),
                TextInput::make('slug')
                    ->label('Internal Slug')
                    ->maxLength(255)
                    ->readonly()
                    ->visible(fn () => auth()->user()?->is_admin),
                Textarea::make('description')
                    ->label('Notes / Description')
                    ->columnSpanFull(),
                Toggle::make('is_active')
                    ->label('Active (Accepting Submissions)')
                    ->default(true),
            ]);
    }
}
