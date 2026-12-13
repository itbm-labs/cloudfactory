<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\DomainKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Services\Audit;
use App\Services\Dns\Zones;
use App\Services\DomainPolicy;
use App\Services\JobDispatcher;
use App\Services\Plugins\Hooks;
use App\Services\WebsiteCopy;
use App\Services\WordPress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clones a website to a new domain (docs/clones.md). The clone is a new live
 * website of the same customer on the same server: it gets the files, a copy of each database,
 * the variables, and the cron jobs (turned off) of the source. A WordPress site of the clone
 * gets the address of the clone. Unlike a staging copy, search engines can index the clone,
 * and it keeps the project environment and the automatic updates of the source. It keeps the
 * plan and the limits of the source only when the user can give them (WebsiteCopy::planOf).
 */
class WebsiteCloneController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs, private DomainPolicy $domains) {}

    public function store(Request $request, string $id): JsonResponse
    {
        $source = $this->findWebsite($request, $id);
        $this->refuseSuspended($source->customer);
        $data = $request->validate([
            'name' => ['required', 'string', 'lowercase', 'regex:'.WebsiteController::DOMAIN],
        ]);
        $name = $data['name'];
        $user = $request->user();
        if (! $source->isPublic()) {
            throw ValidationException::withMessages(['website' => 'The panel clones only a website with a domain.']);
        }
        if ($source->staging_of) {
            throw ValidationException::withMessages(['website' => 'This website is a staging copy. Clone the live website.']);
        }
        if ($source->previewOf()->exists()) {
            throw ValidationException::withMessages(['website' => 'This website is a preview of a pull request. Clone the website of the Git source.']);
        }
        // The panel keeps the settings and the administrator of an app in the record of the
        // app website. A copy of the files does not make such a record.
        if ($source->app()->exists()) {
            throw ValidationException::withMessages(['website' => 'The panel does not clone an app website.']);
        }
        // Adversarial review, finding X1-03: the clone has new databases, and the answer has
        // their passwords.
        abort_if($source->databases()->exists() && ! $user->tokenCan('databases:write'), 403,
            'This website has databases. A clone needs a token with the scope databases:write.');
        // The agent of the server of the website makes the clone. It cannot copy a database
        // that is in a database server on a different server.
        if ($source->databases()->whereHas('databaseServer', fn ($q) => $q->where('server_id', '!=', $source->server_id))->exists()) {
            throw ValidationException::withMessages(['website' => 'This website has a database in a database server on a different server. The panel cannot clone such a website yet.']);
        }
        // The clone is a new website on the server of its source (docs/server-groups.md).
        if (! $source->server->accepts_websites && ! $user->isAdministrator()) {
            throw ValidationException::withMessages(['website' => "The server {$source->server->name} does not accept new websites now. Ask an administrator to clone the website."]);
        }
        WebsiteController::refuseImage($source->image, $source->customer, $user, 'website');
        // An agent with no function "wordpress-clone" hides each copy of a WordPress site from
        // the search engines, as for a staging copy.
        if ($source->wordpress()->where('status', WordPressSite::READY)->exists() && ! $source->server->hasAgentFeature(WordPress::CLONE_FEATURE)) {
            throw ValidationException::withMessages(['website' => "The agent on the server {$source->server->name} cannot clone a WordPress site yet. Update the agent of the server, then try again."]);
        }
        WebsiteCopy::check($source, $user, 'clone');
        // As for a new website, a customer who proves control of a domain takes it from a
        // different website (DomainController::checkName). Then the name is free.
        $proved = DomainController::checkName($this->domains, $name, $source->customer_id, $request);
        $domain = DomainController::newDomain($this->domains, $request, $source->customer_id, $name, DomainKind::Primary, $proved);
        if (Website::where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'The name has already been taken.']);
        }
        // The plugins with the before hook can refuse the new website.
        app(Hooks::class)->check('website.creating', [
            'name' => $name, 'kind' => $source->kind, 'customerId' => $source->customer_id, 'customerName' => $source->customer->name,
            'planId' => WebsiteCopy::plan($source, $user)->id, 'imageId' => $source->image_id, 'serverId' => $source->server_id,
        ], $user);

        // The clone and its job are made together, so that the source cannot go between them
        // (WebsiteCopy::copyingFrom).
        ['website' => $clone, 'credentials' => $credentials, 'wordpress' => $wordpress, 'job' => $job] = DB::transaction(function () use ($source, $user, $name, $domain) {
            $made = WebsiteCopy::make($source, $user, ['name' => $name, 'cloned_from' => $source->id], $domain);

            return $made + ['job' => $this->jobs->dispatch($made['website']->server, AgentAction::CreateWebsite, $made['payload'], "Clone {$source->name} to {$name}", $made['website'])];
        });
        // A DNS zone of the customer with the name in it gets the address records of the clone.
        app(Zones::class)->websiteDomainAdded($clone, $name);
        // The passwords are in the payload for the agent only. The panel removes them when the job ends.
        // The plugin event "website.created" gives the name of the new website, as for a new website.
        Audit::record($request, 'Cloned website', $name, $source->customer_id);

        return response()->json([
            'website' => new WebsiteResource($clone->fresh(['image', 'domains', 'server'])),
            // Shown once. The application of the clone needs these values in place of the ones of the source.
            'databaseCredentials' => $credentials,
            // The database and the user that the agent sets in wp-config.php of the clone.
            ...($wordpress ? ['wordpress' => $wordpress] : []),
            'job' => new JobResource($job),
        ], 202);
    }
}
