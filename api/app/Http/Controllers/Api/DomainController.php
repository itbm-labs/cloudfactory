<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\DomainKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\AgentJob;
use App\Models\Domain;
use App\Models\Website;
use App\Services\Audit;
use App\Services\Dns\Zones;
use App\Services\DomainPolicy;
use App\Services\JobDispatcher;
use App\Services\LogForwarding;
use App\Services\Plugins\Hooks;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * FR-401 to FR-403: a primary domain, redirects and aliases.
 *
 * CF-03: the edge proxy serves a domain only after the customer proves that they control it.
 * The panel gives a token. The customer puts it in a TXT record, and then asks the panel to verify.
 */
class DomainController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs, private DomainPolicy $policy, private Zones $zones) {}

    public function store(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        if (! $website->isPublic()) {
            throw ValidationException::withMessages(['name' => 'A '.Website::KIND_NAMES[$website->kind].' has no public address, so it cannot have a domain.']);
        }
        $data = $request->validate([
            'name' => ['required', 'string', Input::rule('domain')],
            'kind' => ['required', Rule::in([DomainKind::Redirect->value, DomainKind::Alias->value])],
        ]);
        // Audit finding S5: each name starts a certificate order, and a server has a limit of
        // orders. A website thus has a limit of names.
        $limit = (int) config('cloudfactory.domains_per_website');
        if ($website->domains()->count() >= $limit) {
            throw ValidationException::withMessages(['name' => "A website can have {$limit} domains."]);
        }
        $proved = self::checkName($this->policy, $data['name'], $website->customer_id, $request);
        app(Hooks::class)->check('domain.adding', [
            'name' => $data['name'], 'kind' => $data['kind'], 'websiteId' => $website->id, 'websiteName' => $website->name, 'customerId' => $website->customer_id,
        ], $request->user());
        $domain = $website->domains()->create(self::newDomain($this->policy, $request, $website->customer_id, $data['name'], DomainKind::from($data['kind']), $proved));
        $job = $domain->verified() ? $this->addRoute($website, $domain) : null;
        // A DNS zone of the customer with the name in it gets the address records of the website.
        $this->zones->websiteDomainAdded($website, $domain->name);
        Audit::record($request, 'Added domain', "{$website->name} {$data['name']}", $website->customer_id);

        return response()->json(['domain' => WebsiteResource::domain($domain), 'job' => $job ? new JobResource($job) : null], 202);
    }

    /** Checks the TXT record of the domain. When it agrees, the edge proxy starts to serve the domain. */
    public function verify(Request $request, string $websiteId, string $name): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $domain = $website->domains()->where('name', $name)->firstOrFail();
        if ($domain->verified()) {
            return response()->json(['domain' => WebsiteResource::domain($domain), 'job' => null]);
        }
        if (! $this->policy->check($domain)) {
            throw ValidationException::withMessages(['name' => "The TXT record {$domain->verificationRecord()} does not have the value {$domain->verification_token}. DNS changes can take some minutes."]);
        }
        $domain->update(['verified_at' => now()]);
        $job = $this->addRoute($website, $domain);
        Audit::record($request, 'Verified domain', "{$website->name} {$domain->name}", $website->customer_id);

        return response()->json(['domain' => WebsiteResource::domain($domain), 'job' => new JobResource($job)], 202);
    }

    /**
     * FR-401: makes a verified domain the primary domain. The old primary domain becomes an
     * alias. The website takes the name of its primary domain.
     */
    public function makePrimary(Request $request, string $websiteId, string $name): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $domain = $website->domains()->where('name', $name)->firstOrFail();
        if ($domain->kind === DomainKind::Primary) {
            return response()->json(['website' => new WebsiteResource($website), 'job' => null]);
        }
        if (! $domain->verified()) {
            throw ValidationException::withMessages(['name' => 'Verify the domain first.']);
        }
        DB::transaction(function () use ($website, $domain) {
            $website->domains()->where('kind', DomainKind::Primary->value)->update(['kind' => DomainKind::Alias->value]);
            $domain->update(['kind' => DomainKind::Primary]);
            $website->update(['name' => $domain->name]);
        });
        $job = $this->addRoute($website->fresh(), $domain->fresh());
        app(LogForwarding::class)->websiteRenamed($website->fresh());
        Audit::record($request, 'Made domain primary', "{$website->name} {$name}", $website->customer_id);

        return response()->json(['website' => new WebsiteResource($website->fresh(['image', 'domains', 'server'])), 'job' => new JobResource($job)], 202);
    }

    /** FR-402 and FR-403: checks the DNS of a domain again, and asks for a certificate if it is ready. */
    public function check(Request $request, string $websiteId, string $name): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $domain = $website->domains()->where('name', $name)->firstOrFail();
        if (! $domain->verified()) {
            throw ValidationException::withMessages(['name' => 'Verify the domain first.']);
        }
        $domain->update(['certificate_state' => 'pending']);
        $job = $this->addRoute($website, $domain);

        return response()->json(['domain' => WebsiteResource::domain($domain->fresh()), 'job' => new JobResource($job)], 202);
    }

    public function destroy(Request $request, string $websiteId, string $name): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $domain = $website->domains()->where('name', $name)->firstOrFail();
        if ($domain->kind === DomainKind::Primary) {
            throw ValidationException::withMessages(['name' => 'Make a different domain primary first.']);
        }
        $domain->delete();
        $job = $domain->verified()
            ? $this->jobs->dispatch($website->server, AgentAction::RemoveDomain, ['websiteId' => $website->id, 'domain' => $domain->name], "Remove domain {$domain->name}", $website)
            : null;
        $this->zones->websiteDomainRemoved($website->customer_id, $name);
        Audit::record($request, 'Removed domain', "{$website->name} {$name}", $website->customer_id);

        return response()->json(['job' => $job ? new JobResource($job) : null], 202);
    }

    /**
     * Refuses a reserved domain and a domain of a different website. A domain that a different
     * customer has does not block the customer that controls it.
     *
     * R-04 and audit finding S5: when a different customer has the domain, the customer must
     * first prove control of it. Then the panel takes the domain from the other website: it
     * removes a redirect or an alias, and it parks a website that has the domain as its primary
     * domain under an internal name. The panel never removes a domain of a different customer
     * with no proof.
     *
     * - A domain that the other customer did not verify: the proof is a verified domain of the
     *   customer itself, or the DNS TXT record below.
     * - A domain that the other customer verified, for example before the domain got a new
     *   owner: the proof is the DNS TXT record only.
     *
     * The method returns true when the customer proved control here, so that the new domain is
     * verified at once.
     *
     * @throws ValidationException
     */
    public static function checkName(DomainPolicy $policy, string $name, string $customerId, Request $request, string $field = 'name'): bool
    {
        // Adversarial review, finding A2-01: the panel gives a name that ends with ".invalid" to
        // a website that lost its domain. A user cannot use such a name.
        if ($policy->isBlocked($name)) {
            throw ValidationException::withMessages([$field => 'This name is blocked. Ask your provider.']);
        }
        if ($policy->isReserved($name) || str_ends_with($name, '.invalid')) {
            throw ValidationException::withMessages([$field => 'This domain is reserved for the panel or a server.']);
        }
        $existing = Domain::with('website.server')->where('name', $name)->first();
        if (! $existing) {
            return false;
        }
        if ($existing->website->customer_id === $customerId) {
            throw ValidationException::withMessages([$field => 'This domain is in use.']);
        }
        $record = "add a TXT record _cloudfactory-challenge.{$name} with the value {$policy->claimToken($customerId, $name)}, and then try again. DNS changes can take some minutes.";
        if ($existing->verified()) {
            if (! $policy->proves($customerId, $name)) {
                throw ValidationException::withMessages([$field => "This domain is in use. If you control the domain now, {$record}"]);
            }
        } elseif (! $policy->preVerified($request->user(), $customerId, $name) && ! $policy->proves($customerId, $name)) {
            throw ValidationException::withMessages([$field => "A different website uses this domain but has not proved control of it. If you control the domain, {$record}"]);
        }
        self::release($existing, $request);

        return true;
    }

    /**
     * Takes a domain from a website, because a different customer proved control of it. A
     * website keeps its files when it loses its primary domain: it gets an internal name.
     */
    private static function release(Domain $domain, Request $request): void
    {
        $website = $domain->website;
        $name = $domain->name;
        $served = $domain->verified();
        if ($domain->kind === DomainKind::Primary) {
            do {
                $parked = 'parked-'.strtolower($website->id).'-'.bin2hex(random_bytes(4)).'.invalid';
            } while (Website::where('name', $parked)->exists() || Domain::where('name', $parked)->exists());
            $domain->update(['name' => $parked, 'verified_at' => null]);
            $website->update(['name' => $parked]);
            app(LogForwarding::class)->websiteRenamed($website);
            Audit::record($request, 'Parked website, because a different customer proved control of its domain', "{$name} → {$parked}", $website->customer_id);
        } else {
            $domain->delete();
            Audit::record($request, 'Removed domain, because a different customer proved control of it', "{$website->name} {$name}", $website->customer_id);
        }
        app(Zones::class)->websiteDomainRemoved($website->customer_id, $name);
        // The edge proxy of the other website stops serving the domain.
        if ($served) {
            app(JobDispatcher::class)->dispatch($website->server, AgentAction::RemoveDomain, ['websiteId' => $website->id, 'domain' => $name], "Remove domain {$name}", $website);
        }
    }

    /** The attributes of a new domain, verified at once when the policy permits or when the customer proved control. */
    public static function newDomain(DomainPolicy $policy, Request $request, string $customerId, string $name, DomainKind $kind, bool $proved = false): array
    {
        return [
            'name' => $name,
            'kind' => $kind,
            'verification_token' => 'cf-'.Str::lower(Str::random(40)),
            'verified_at' => $proved || $policy->preVerified($request->user(), $customerId, $name) ? now() : null,
        ];
    }

    private function addRoute(Website $website, Domain $domain): AgentJob
    {
        return self::serve($this->jobs, $website, $domain);
    }

    /** Tells the edge proxy of the website to serve a verified domain, and to get its certificate. */
    public static function serve(JobDispatcher $jobs, Website $website, Domain $domain): AgentJob
    {
        if ($domain->certificate_state !== 'pending') {
            $domain->update(['certificate_state' => 'pending']);
        }

        return $jobs->dispatch($website->server, AgentAction::AddDomain, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'domain' => $domain->name,
            'kind' => $domain->kind->value,
            'primary' => $website->name,
        ], "Add domain {$domain->name}", $website);
    }
}
