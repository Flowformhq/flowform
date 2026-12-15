<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendChatNotification;
use App\Mail\SubmissionReceived;
use App\Models\Form;
use App\Models\Submission;
use App\Services\WebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PublicEndpointController extends Controller
{
    /**
     * Submit to a form endpoint
     *
     * Accepts a submission for an endpoint-mode form (`type: endpoint`), identified by slug, UUID or access key.
     * Send any field names you like; reserved control fields are stripped before storage.
     * `POST /api/v1/f/{slug}` always answers with JSON. The browser path `POST /f/{slug}` (same handler) redirects
     * to the form's Redirect URL or an allowed `_next` URL when the client doesn't ask for JSON.
     *
     * @group Endpoints
     *
     * @unauthenticated
     *
     * @urlParam slug string required Form slug, UUID or access key. Example: contact-us
     *
     * @queryParam _source string Attribution tag stored in `meta.source` (lowercase letters, digits, dashes; max 64). Example: astro
     * @queryParam _secret string Per-form server secret, for server-to-server posts that can't send the `X-FlowForm-Secret` header. No-example
     *
     * @header X-FlowForm-Secret Per-form server secret (skips origin and captcha checks when valid). No-example
     *
     * @bodyParam email string Any form field; field names are free-form. Example: alice@example.com
     * @bodyParam message string Any form field. Example: Hello from my site
     * @bodyParam _gotcha string Honeypot. Leave empty; a non-empty value silently discards the submission. Example:
     * @bodyParam _next string Redirect URL for the browser path (alias `_redirect`): a relative path, or an absolute URL that must match APP_URL, the form's Allowed Domains or FLOWFORM_ALLOWED_REDIRECT_HOSTS. No-example
     * @bodyParam cf-turnstile-response string Turnstile token, required when the form has Turnstile enabled. No-example
     * @bodyParam h-captcha-response string hCaptcha token, required when the form has hCaptcha enabled. No-example
     *
     * @response 200 scenario="stored" {"success":true,"message":"Submission received","id":"22c7a46f-fca5-4ad8-8348-14ccd6fd7cb0"}
     * @response 200 scenario="honeypot filled (discarded)" {"success":true,"message":"Submission received","id":null}
     * @response 403 scenario="origin not allowed" {"success":false,"error":"Submissions are not permitted from this domain origin."}
     * @response 403 scenario="server secret required" {"success":false,"error":"Endpoint secret is required."}
     * @response 403 scenario="invalid server secret" {"success":false,"error":"Invalid endpoint secret."}
     * @response 404 scenario="unknown or inactive form" {"success":false,"error":"Form endpoint not found or inactive."}
     * @response 422 scenario="captcha missing" {"success":false,"error":"Captcha verification token missing."}
     * @response 422 scenario="captcha failed" {"success":false,"error":"Captcha verification failed."}
     * @response 422 scenario="upload rejected" {"success":false,"error":"File upload validation failed.","errors":{"attachment":["The attachment field must be a file of type: pdf, png, jpg."]}}
     * @response 429 scenario="owner out of quota (metered instances)" {"success":false,"error":"Submission quota or credits exhausted for this form endpoint. Top up pay-as-you-go credits for as low as $1 at https://flowformhq.com."}
     */
    public function submit(Request $request, string $slug): JsonResponse|RedirectResponse
    {
        // 1. Resolve form by access_key, slug, or uuid
        $form = Form::where('access_key', $slug)
            ->orWhere('slug', $slug)
            ->when(Str::isUuid($slug), fn ($query) => $query->orWhere('uuid', $slug))
            ->active()
            ->first();

        if (! $form || ! $form->isEndpoint()) {
            return response()->json([
                'success' => false,
                'error' => 'Form endpoint not found or inactive.',
            ], 404)->header('Access-Control-Allow-Origin', '*');
        }

        // 2. Endpoint Server-to-Server Secret Check (skips origin + captcha when valid)
        $rawSecret = $request->header('X-FlowForm-Secret') ?? $request->query('_secret');
        $hasValidSecret = false;

        if ($rawSecret !== null && $rawSecret !== '') {
            if (! is_string($rawSecret) || ! $form->verifyEndpointSecret($rawSecret)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Invalid endpoint secret.',
                ], 403)->header('Access-Control-Allow-Origin', '*');
            }

            $hasValidSecret = true;
        } elseif ($form->endpoint_secret_required) {
            return response()->json([
                'success' => false,
                'error' => 'Endpoint secret is required.',
            ], 403)->header('Access-Control-Allow-Origin', '*');
        }

        // 2b. Check Allowed Domain / Origin
        if (! $hasValidSecret) {
            $origin = $request->header('origin') ?: $request->header('referer');
            if (! $form->isAllowedOrigin($origin)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Submissions are not permitted from this domain origin.',
                ], 403)->header('Access-Control-Allow-Origin', '*');
            }
        }

        // 3. Honeypot spam check: silently discard spam submissions
        $isSpam = ! empty($request->input('_gotcha')) || ! empty($request->input('_honeypot'));

        if ($isSpam) {
            return $this->respondSuccess($request, $form, null);
        }

        // 3b. Server-Side Captcha Verification (Cloudflare Turnstile, hCaptcha)
        if (! $hasValidSecret && $form->hasCaptcha()) {
            $token = match ($form->captcha_provider) {
                'turnstile' => $request->input('cf-turnstile-response')
                    ?: $request->input('_turnstile')
                    ?: $request->input('g-recaptcha-response'),
                'hcaptcha' => $request->input('h-captcha-response')
                    ?: $request->input('_hcaptcha'),
                default => null,
            };

            if (empty($token)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Captcha verification token missing.',
                ], 422)->header('Access-Control-Allow-Origin', '*');
            }

            if (! $form->verifyCaptcha($token, $request->ip())) {
                return response()->json([
                    'success' => false,
                    'error' => 'Captcha verification failed.',
                ], 422)->header('Access-Control-Allow-Origin', '*');
            }
        }

        // 4. Quota & Pay-As-You-Go Credits Check for Form Owner
        $hasEmail = ! empty($form->notification_email);
        if (config('flowform.metering.enabled', false)) {
            if ($form->user && ! $form->user->canReceiveSubmissions($hasEmail)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Submission quota or credits exhausted for this form endpoint. Top up pay-as-you-go credits for as low as $1 at https://flowformhq.com.',
                ], 429)->header('Access-Control-Allow-Origin', '*');
            }
        }

        $files = $request->allFiles();
        $fileCount = count(Arr::flatten($files));

        if ($fileCount > 0) {
            $maxFiles = (int) config('flowform.uploads.max_files');
            if ($fileCount > $maxFiles) {
                return response()->json([
                    'success' => false,
                    'error' => "The maximum number of allowed files is {$maxFiles}.",
                    'errors' => ['files' => ["The maximum number of allowed files is {$maxFiles}."]],
                ], 422)->header('Access-Control-Allow-Origin', '*');
            }

            $allowed = implode(',', (array) config('flowform.uploads.allowed_mimes'));
            $fileRules = ['file', 'max:'.(int) config('flowform.uploads.max_kb'), 'mimes:'.$allowed, 'extensions:'.$allowed];
            $validator = Validator::make($files, collect($files)
                ->mapWithKeys(fn ($value, $field) => [(is_array($value) ? "{$field}.*" : $field) => $fileRules])
                ->all());

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'error' => 'File upload validation failed.',
                    'errors' => $validator->errors()->toArray(),
                ], 422)->header('Access-Control-Allow-Origin', '*');
            }
        }

        $submissionUuid = Str::uuid()->toString();
        $uploadedFilesData = collect($files)
            ->map(fn ($value) => is_array($value)
                ? array_map(fn (UploadedFile $file) => $this->storeUpload($file, $submissionUuid), $value)
                : $this->storeUpload($value, $submissionUuid))
            ->all();

        // 5. Clean and Store Payload (with Field-Level AES-256 Encryption if enabled)
        $reservedKeys = [
            '_gotcha',
            '_honeypot',
            '_next',
            '_redirect',
            '_token',
            '_method',
            '_secret',
            '_source',
            'cf-turnstile-response',
            '_turnstile',
            'g-recaptcha-response',
            'h-captcha-response',
            '_hcaptcha',
        ];
        $data = collect($request->all())
            ->except($reservedKeys)
            ->merge($uploadedFilesData)
            ->all();

        $meta = [
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'referer' => $request->header('referer'),
        ];

        $rawSource = $request->query('_source') ?? $request->input('_source');
        if (is_string($rawSource) && preg_match('/^[a-z0-9-]{1,64}$/', $rawSource) === 1) {
            $meta['source'] = $rawSource;
        }

        $submission = new Submission([
            'form_id' => $form->id,
            'uuid' => $submissionUuid,
            'status' => 'completed',
            'is_encrypted' => (bool) $form->is_encrypted,
            'current_step' => 1,
            'data' => $data,
            'meta' => $meta,
        ]);
        $submission->save();

        // 6. Dispatch Notification Email (Amazon SES Relay / Custom In-App SMTP)
        if ($hasEmail) {
            if ($form->recipients()->count() === 0) {
                $form->syncNotificationRecipients();
            }

            $recipients = $form->recipients()
                ->whereNotNull('verified_at')
                ->pluck('email')
                ->all();

            if (! empty($recipients)) {
                try {
                    Mail::to($recipients)->send(new SubmissionReceived($form, $submission));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        // 7. Dispatch Outbound Webhooks (legacy webhook_url + active REST hook subscriptions)
        try {
            app(WebhookDispatcher::class)->dispatchForSubmission($form, $submission);
        } catch (\Throwable $e) {
            report($e);
        }

        // 8. Dispatch Chat Notification Channels (Slack, Discord, Telegram)
        foreach ($form->notificationChannels()->where('is_active', true)->get() as $channel) {
            try {
                SendChatNotification::dispatch($channel, $submission);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // 9. Deduct Metred Pay-As-You-Go Credits (1 credit for webhook/DB, 5 credits for email relay)
        if (config('flowform.metering.enabled', false)) {
            $form->user?->deductCredits($hasEmail);
        }

        return $this->respondSuccess($request, $form, $submission);
    }

    /** @return array{name: string, size: int, mime: string, path: string} */
    protected function storeUpload(UploadedFile $file, string $submissionUuid): array
    {
        $path = $file->storeAs(
            "submissions/{$submissionUuid}",
            Str::random(40).'.'.$file->guessExtension(),
            ['disk' => config('flowform.uploads.disk')]
        );

        return [
            'name' => str_replace(['/', '\\'], '_', $file->getClientOriginalName()),
            'size' => (int) $file->getSize(),
            'mime' => (string) $file->getMimeType(),
            'path' => (string) $path,
        ];
    }

    protected function respondSuccess(Request $request, Form $form, ?Submission $submission): JsonResponse|RedirectResponse
    {
        $candidateUrl = $request->input('_next') ?: $request->input('_redirect');
        $redirectUrl = null;

        if ($candidateUrl && $this->isAllowedRedirectUrl($candidateUrl, $form)) {
            $redirectUrl = $candidateUrl;
        } elseif ($form->redirect_url) {
            $redirectUrl = $form->redirect_url;
        }

        // If client explicitly expects JSON or is accessing the api/ prefix route
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => true,
                'message' => 'Submission received',
                'id' => $submission?->uuid,
            ], 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Requested-With');
        }

        if ($redirectUrl) {
            return redirect()->away($redirectUrl);
        }

        return response()->json([
            'success' => true,
            'message' => 'Submission received',
            'id' => $submission?->uuid,
        ], 200)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Requested-With');
    }

    /**
     * Validate whether a redirect target is safe against open-redirect attacks.
     */
    protected function isAllowedRedirectUrl(?string $url, ?Form $form = null): bool
    {
        if (empty($url)) {
            return false;
        }

        // Browsers treat "\" as "/" and ignore tabs/newlines, while parse_url does not, so e.g. "https://evil.test\@example.com" would pass the host check yet land on evil.test.
        if (preg_match('/[\\\\\x00-\x20\x7f]/', $url) === 1) {
            return false;
        }

        // Safe relative internal path: starts with '/', but not '//' or '/\'
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//') && ! str_starts_with($url, '/\\')) {
            return true;
        }

        $parsed = parse_url($url);
        if (! is_array($parsed) || empty($parsed['host']) || isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $scheme = strtolower($parsed['scheme'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower($parsed['host']);

        // Check against APP_URL host
        $appUrl = config('app.url');
        if ($appUrl) {
            $appHost = parse_url((string) $appUrl, PHP_URL_HOST);
            if ($appHost && strtolower($appHost) === $host) {
                return true;
            }
        }

        if ($form && $form->matchesAllowedDomain($host)) {
            return true;
        }

        // Check configured allowed hosts
        $allowedHosts = (array) config('flowform.allowed_redirect_hosts', []);
        foreach ($allowedHosts as $pattern) {
            if (Form::hostMatchesPattern($host, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }
}
