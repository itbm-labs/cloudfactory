<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SecretAccount;
use App\Models\SecretRef;
use App\Services\Audit;
use App\Services\Secrets\Kinds;
use App\Services\Secrets\Secrets;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The accounts at secret managers (docs/secret-managers.md): HashiCorp Vault or OpenBao,
 * Infisical and Doppler. Each account belongs to one customer. The environment variables of
 * the websites, the projects and the environments of that customer can point to a secret in it.
 *
 * The API never gives a credential back. It gives the names of the credentials that have a
 * value, and the settings, which are not secret.
 */
class SecretAccountController extends Controller
{
    /** The most accounts of one customer. */
    public const MAX_ACCOUNTS = 20;

    public function __construct(private Secrets $secrets) {}

    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return SecretAccount::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    private function find(Request $request, string $id): SecretAccount
    {
        return $this->visible($request)->withCount(['refs' => fn (Builder $q) => $q->own()])->findOrFail($id);
    }

    /** The accounts that the user can see, and the kinds with their fields. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['customerId' => ['nullable', 'string', 'max:64']]);
        $accounts = $this->visible($request)
            ->when($request->query('customerId'), fn (Builder $q, string $id) => $q->where('customer_id', $id))
            ->withCount(['refs' => fn (Builder $q) => $q->own()])->orderBy('name')->get();

        return response()->json([
            'data' => $accounts->map(fn (SecretAccount $a) => self::present($a))->values(),
            'kinds' => Kinds::all(),
        ]);
    }

    /** Adds an account. The panel signs in with the credentials before it keeps them. */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u'],
            'kind' => ['required', 'string', 'in:'.implode(',', SecretAccount::KINDS)],
            'address' => ['nullable', 'string', 'max:255'],
            'credentials' => ['present', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:4096'],
            'settings' => ['sometimes', 'array'],
            'settings.*' => ['nullable', 'string', 'max:200'],
            'customerId' => ['nullable', 'string', 'max:64'],
        ], ['name.regex' => 'Enter the name on one line.']);
        $customerId = $data['customerId'] ?? $user->customer_id;
        // An account always belongs to one customer: its credentials can read each secret that
        // they permit, so a different customer never uses it.
        if ($customerId === null || ! $user->canSeeCustomer($customerId)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $name = trim($data['name']);
        if (SecretAccount::where('customer_id', $customerId)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'The customer has a secret manager account with this name.']);
        }
        if (SecretAccount::where('customer_id', $customerId)->count() >= self::MAX_ACCOUNTS) {
            throw ValidationException::withMessages(['name' => 'A customer can have '.self::MAX_ACCOUNTS.' secret manager accounts. Remove an account that you do not use.']);
        }
        $definition = Kinds::get($data['kind']);
        $account = new SecretAccount(['customer_id' => $customerId, 'kind' => $data['kind'], 'name' => $name]);
        $this->fill($account, $definition, $data, $user->isAdministrator());
        $account->save();
        Audit::record($request, 'Added secret manager account', "{$account->name} ({$definition['name']})", $customerId);

        return response()->json(self::present($account), 201);
    }

    /**
     * Changes the name, the address, the settings or the credentials of an account. An empty
     * credential keeps its current value. The panel signs in again after a change of the
     * address, the settings or the credentials.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $account = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'credentials' => ['sometimes', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:4096'],
            'settings' => ['sometimes', 'array'],
            'settings.*' => ['nullable', 'string', 'max:200'],
        ], ['name.regex' => 'Enter the name on one line.']);
        if (array_key_exists('name', $data)) {
            $name = trim($data['name']);
            if (SecretAccount::where('customer_id', $account->customer_id)->where('name', $name)->whereKeyNot($account->id)->exists()) {
                throw ValidationException::withMessages(['name' => 'The customer has a secret manager account with this name.']);
            }
            $account->name = $name;
        }
        $definition = Kinds::get($account->kind);
        if (array_intersect(array_keys($data), ['address', 'credentials', 'settings']) !== []) {
            $this->fill($account, $definition, $data + ['credentials' => []], $request->user()->isAdministrator());
        }
        $account->save();
        Audit::record($request, 'Changed secret manager account', "{$account->name} ({$definition['name']})", $account->customer_id);

        return response()->json(self::present($account));
    }

    /** Signs in again with the account, and records the result. */
    public function check(Request $request, string $id): JsonResponse
    {
        $account = $this->find($request, $id);
        $this->secrets->check($account);

        return response()->json(self::present($account));
    }

    /**
     * Removes an account. An account that variables use stays: remove the references first. The
     * copies on the previews that get the variables of their website go with the account. The
     * user cannot change them, and the next deploy of the preview copies the references again.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $account = $this->find($request, $id);
        $used = $account->refs()->own()->with(['website:id,name', 'project:id,name', 'environment.project:id,name', 'gitSource.website:id,name'])->orderBy('name')->get();
        if ($used->isNotEmpty()) {
            $count = $used->count();
            $names = $used->take(5)->map(fn (SecretRef $ref) => "{$ref->name} ({$ref->ownerName()})")->implode(', ').($count > 5 ? ' and '.($count - 5).' more' : '');
            throw ValidationException::withMessages(['account' => "{$count} ".($count === 1 ? 'variable uses' : 'variables use')." this account: {$names}. Remove the references first."]);
        }
        DB::transaction(function () use ($account) {
            $account->refs()->delete();
            $account->delete();
        });
        Audit::record($request, 'Removed secret manager account', "{$account->name} ({$account->kind})", $account->customer_id);

        return response()->json(null, 204);
    }

    /**
     * Checks and sets the address, the settings and the credentials, then signs in. Only an
     * administrator can set an address in a private network.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function fill(SecretAccount $account, array $definition, array $data, bool $administrator): void
    {
        $moved = false;
        if ($definition['fixedAddress']) {
            $account->address = $definition['address'];
            $account->private_address = false;
        } elseif (array_key_exists('address', $data) || ! $account->exists) {
            $address = self::normalise(rtrim(trim((string) ($data['address'] ?? '')), '/')) ?: $definition['address'];
            if ($address === '') {
                throw ValidationException::withMessages(['address' => 'Enter the address of the secret manager, for example https://vault.example.com:8200.']);
            }
            // The same address keeps its permission: a customer can save the form again.
            $private = $address === $account->address ? ($account->private_address || $administrator) : $administrator;
            $refusal = $this->secrets->refuseAddress($address, $private);
            if ($refusal !== null) {
                throw ValidationException::withMessages(['address' => $refusal]);
            }
            $moved = $account->exists && $address !== $account->address;
            $account->address = $address;
            $account->private_address = $private;
        }
        $settings = Kinds::settings($definition, $data['settings'] ?? [], $account->settings ?? []);
        $account->settings = $settings ?: null;
        // A new address needs the credentials again: the panel never sends the credentials that
        // it keeps to a different host. A user who changes the address can then not get a
        // credential that a different user gave, for example the token of a Vault server of the
        // provider.
        $current = $account->exists && ! $moved ? ($account->credentials ?? []) : [];
        $account->credentials = Kinds::credentials($definition, $data['credentials'] ?? [], $current, $settings);
        $error = $this->secrets->signIn($account);
        if ($error !== null) {
            throw ValidationException::withMessages(['credentials' => $error]);
        }
        $account->checked_at = now();
        $account->check_error = null;
    }

    /**
     * The address with the scheme and the host in lower case. The panel finds the default port
     * from the scheme, and pins the host name to the addresses that it checked.
     */
    private static function normalise(string $address): string
    {
        return (string) preg_replace_callback('#^([A-Za-z][A-Za-z0-9+.-]*://)(\[[^\]/]*\]|[^/:?\#@\[]*)(?=[:/?\#]|$)#', fn (array $m) => strtolower($m[1].$m[2]), $address);
    }

    /** @return array<string, mixed> */
    public static function present(SecretAccount $a): array
    {
        return [
            'id' => $a->id,
            'customerId' => $a->customer_id,
            'kind' => $a->kind,
            'name' => $a->name,
            'address' => $a->address,
            // True when an administrator set the address. Only then can it be in a private network.
            'privateAddress' => (bool) $a->private_address,
            'settings' => (object) ($a->settings ?? []),
            // The names of the credentials that have a value. The API never gives the values.
            'credentials' => array_keys($a->credentials ?? []),
            // The copies on the previews that get the variables of their website do not count.
            'variables' => (int) ($a->refs_count ?? $a->refs()->own()->count()),
            'checkedAt' => $a->checked_at?->toIso8601String(),
            'checkError' => $a->check_error,
            'createdAt' => $a->created_at?->toIso8601String(),
        ];
    }
}
