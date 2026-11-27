<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Models\MailAccount;
use App\Policies\MailAccountPolicy;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailConnector;
use App\Webmail\ProviderPresets;
use App\Webmail\WebmailAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Webmail account management. Every remote connection goes through
 * MailConnector (SSRF guard); credentials are never serialized.
 */
class AccountController extends Controller
{
    /** Secret keys that, when blank on edit, keep the stored value. */
    private const SECRET_KEYS = ['password', 'api_key', 'api_secret'];

    public function __construct(private readonly MailConnector $connector) {}

    public function page(Request $request): Response
    {
        return Inertia::render('Settings/Accounts', [
            'accounts' => $this->listFor($request),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->listFor($request));
    }

    public function providers(Request $request, ProviderPresets $presets): JsonResponse
    {
        return response()->json($presets->all($request->user()));
    }

    public function test(Request $request): JsonResponse
    {
        $existing = $this->existingFor($request);

        $resolved = $this->resolve($request, $existing);
        $this->probe($resolved);

        return response()->json(['ok' => true, 'incoming' => ['ok' => true], 'outgoing' => ['ok' => true]]);
    }

    public function store(Request $request): JsonResponse
    {
        $meta = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => [
                'required', 'email:rfc', 'max:254',
                Rule::unique('mail_accounts', 'email')->where('user_id', $request->user()->id),
            ],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $resolved = $this->resolve($request, null);
        $this->probe($resolved);

        $account = new MailAccount($meta + $resolved);
        $account->user_id = $request->user()->id;
        $account->save();

        return response()->json($this->present($account), 201);
    }

    public function update(Request $request, MailAccount $account): JsonResponse
    {
        $this->authorizeAccount($request, $account, 'update');

        $meta = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        // Only re-test (and re-save) the connections when the request touches them.
        if ($request->hasAny(['incoming', 'outgoing', 'incoming_driver', 'outgoing_driver'])) {
            $resolved = $this->resolve($request, $account);
            $this->probe($resolved);
            $account->fill($resolved);
            $account->last_error = null;
        }

        $account->fill($meta)->save();

        return response()->json($this->present($account));
    }

    public function destroy(Request $request, MailAccount $account): JsonResponse
    {
        $this->authorizeAccount($request, $account, 'delete');

        $account->delete();

        return response()->json(null, 204);
    }

    /**
     * Builds the validated driver configs, merging stored secrets on edit.
     *
     * @return array{incoming_driver: string, incoming_config: array, outgoing_driver: string, outgoing_config: array}
     */
    private function resolve(Request $request, ?MailAccount $existing): array
    {
        $data = $request->validate([
            'incoming_driver' => [$existing ? 'sometimes' : 'required', Rule::in($this->connector->incomingDriverNames())],
            'outgoing_driver' => [$existing ? 'sometimes' : 'required', Rule::in($this->connector->outgoingDriverNames())],
            'incoming' => [$existing ? 'sometimes' : 'required', 'array'],
            'outgoing' => [$existing ? 'sometimes' : 'required', 'array'],
        ]);

        $incomingDriver = $data['incoming_driver'] ?? $existing?->incoming_driver;
        $outgoingDriver = $data['outgoing_driver'] ?? $existing?->outgoing_driver;

        $incomingInput = $data['incoming'] ?? ($existing && $existing->incoming_driver === $incomingDriver ? $existing->incoming_config : []);
        $outgoingInput = $data['outgoing'] ?? ($existing && $existing->outgoing_driver === $outgoingDriver ? $existing->outgoing_config : []);
        abort_unless(app(WebmailAccess::class)->canConfigure($request->user(), $incomingDriver, (array) $incomingInput, $outgoingDriver, (array) $outgoingInput), 403);

        $incoming = $this->mergeConfig(
            $data['incoming'] ?? [],
            $existing && $existing->incoming_driver === $incomingDriver ? $existing->incoming_config : [],
        );
        $outgoing = $this->mergeConfig(
            $data['outgoing'] ?? [],
            $existing && $existing->outgoing_driver === $outgoingDriver ? $existing->outgoing_config : [],
        );

        // Validate both sides so the form can show every problem at once.
        $errors = [];
        $incomingConfig = $outgoingConfig = [];

        try {
            $incomingConfig = $this->connector->validateIncoming($incomingDriver, $incoming);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }

        try {
            $outgoingConfig = $this->connector->validateOutgoing($outgoingDriver, $outgoing);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'incoming_driver' => $incomingDriver,
            'incoming_config' => $incomingConfig,
            'outgoing_driver' => $outgoingDriver,
            'outgoing_config' => $outgoingConfig,
        ];
    }

    /** Provided values win; blank secrets fall back to the stored ones. */
    private function mergeConfig(array $provided, array $stored): array
    {
        foreach (self::SECRET_KEYS as $key) {
            if (array_key_exists($key, $provided) && ($provided[$key] === null || $provided[$key] === '')) {
                unset($provided[$key]);
            }
        }

        return array_merge($stored, $provided);
    }

    /** Tests both connections and reports each failure under its own key. */
    private function probe(array $resolved): void
    {
        $errors = [];

        try {
            $this->connector->storeFor($resolved['incoming_driver'], $resolved['incoming_config'])->testConnection();
        } catch (ConnectionFailed $e) {
            $errors['incoming'] = [$e->getMessage()];
        }

        try {
            $this->connector->senderFor($resolved['outgoing_driver'], $resolved['outgoing_config'])->testConnection();
        } catch (ConnectionFailed $e) {
            $errors['outgoing'] = [$e->getMessage()];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function existingFor(Request $request): ?MailAccount
    {
        if (! $request->filled('account_id')) {
            return null;
        }

        $account = MailAccount::findOrFail($request->integer('account_id'));
        $this->authorizeAccount($request, $account, 'update');

        return $account;
    }

    /**
     * Asks MailAccountPolicy directly (not through Gate) so a global Gate::before
     * hook, such as the permissions package's, cannot bypass or break ownership checks.
     */
    private function authorizeAccount(Request $request, MailAccount $account, string $ability): void
    {
        abort_unless(app(MailAccountPolicy::class)->{$ability}($request->user(), $account), 403);
    }

    /** @return list<array<string, mixed>> */
    private function listFor(Request $request): array
    {
        return $request->user()->mailAccounts()
            ->orderBy('name')
            ->get()
            ->map(fn (MailAccount $account) => $this->present($account))
            ->all();
    }

    /** The `Account` JSON shape; deliberately has no credentials. */
    private function present(MailAccount $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'email' => $account->email,
            'color' => $account->color,
            'incoming_driver' => $account->incoming_driver,
            'outgoing_driver' => $account->outgoing_driver,
            'last_synced_at' => $account->last_synced_at?->toIso8601String(),
            'last_error' => $account->last_error,
        ];
    }
}
