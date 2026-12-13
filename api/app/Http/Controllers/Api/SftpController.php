<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\AgentJob;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\SessionAccess;
use App\Services\WebsiteTransfer;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec section 10: SFTP access to the files of a website. The owner signs in as the Unix user
 * of the website with an SSH key. The server refuses passwords. With no SSH shell, it allows
 * only SFTP, in the directory of the website. With the SSH shell, a shell, commands such as
 * rsync and Git, and SFTP run in the container of the website (docs/security.md#the-ssh-shell).
 */
class SftpController extends Controller
{
    use Concerns;

    /** The same format as validate.SSHKey in the agent: one public key with no options. */
    public const SSH_KEY = InputRules::SSH_KEY;

    public function __construct(private JobDispatcher $jobs) {}

    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            // The SSH shell. A request with no value keeps the value of the website.
            'shell' => ['sometimes', 'boolean'],
            // SFTP accepts SSH keys only. An old client that asks for a password gets an error.
            'newPassword' => ['prohibited'],
            'removePassword' => ['prohibited'],
            'authorizedKeys' => ['sometimes', 'array', 'max:20'],
            'authorizedKeys.*' => ['string', 'max:8192', 'regex:'.self::SSH_KEY],
        ], [
            'newPassword.prohibited' => 'SFTP accepts SSH keys only. Add a public key.',
            'removePassword.prohibited' => 'SFTP accepts SSH keys only. Add a public key.',
        ]);
        // The key of a user of the old customer must not go to the website of a new customer
        // (WebsiteTransfer). The row of the website stays locked until the job is made.
        [$job, $events] = DB::transaction(function () use ($website, $data) {
            WebsiteTransfer::refuseNewCustomer($website, 'enabled');

            return $this->change($website, $data);
        });
        foreach ($events as $each) {
            Audit::record($request, $each, $website->name, $website->customer_id);
        }

        return response()->json(['sftp' => (new WebsiteResource($website))->toArray($request)['sftp'], 'job' => new JobResource($job)], 202);
    }

    /**
     * Makes the SetSftp job of a change, and gives the job and the titles of the audit events.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: AgentJob, 1: list<string>}
     */
    private function change(Website $website, array $data): array
    {
        // The newest state that the panel asked for: a SetSftp job that is not complete has it.
        $current = JobDispatcher::sftpPayload($website);
        $keys = array_values(array_unique(array_map('trim', $data['authorizedKeys'] ?? $current['authorizedKeys'])));
        $shell = (bool) ($data['shell'] ?? $current['shell']);
        if ($data['enabled'] && $keys === []) {
            throw ValidationException::withMessages(['authorizedKeys' => 'Add an SSH public key to turn on SFTP.']);
        }
        if ($data['enabled']) {
            // Audit finding F01: a website that the panel could not make has files on the server,
            // but no container. Its owner must not change these files before "Try again", which
            // makes the directories of the website again.
            WebsiteController::refuseFailed($website);
            // Audit finding F05: a suspension turns SFTP off. It stays off until the suspension ends.
            abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you turn on SFTP.');
        }
        // The SSH shell needs the plan switch and a built-in image when the request turns on the
        // shell, also while SFTP is off, or turns on SFTP with the shell. A website can keep a
        // shell that its plans do not allow, for example after a change of the plan of its
        // reseller. A request that turns on SFTP and does not give the shell turns it off.
        if ($shell && (! $current['shell'] || ($data['enabled'] && ! $current['enabled'])) && ! SessionAccess::allowsShell($website)) {
            $shell = array_key_exists('shell', $data) ? $this->refuseShell($website) : false;
        }
        // The titles tell what the request changes. A request that changes only the shell names
        // the shell. SFTP that is off and stays off: the request changes only the keys.
        $shellEvent = $shell !== $current['shell'] ? ($shell ? 'Turned on the SSH shell' : 'Turned off the SSH shell') : null;
        $onlyShell = $shellEvent !== null && (bool) $data['enabled'] === $current['enabled'] && $keys === array_values($current['authorizedKeys']);
        [$title, $event] = match (true) {
            $onlyShell => [$shell ? 'Turn on the SSH shell' : 'Turn off the SSH shell', null],
            (bool) $data['enabled'] => ['Set SFTP access', 'Changed SFTP access'],
            ! $current['enabled'] => ['Save the keys for SFTP access', 'Changed the keys for SFTP access'],
            default => ['Turn off SFTP access', 'Turned off SFTP access'],
        };
        $job = $this->jobs->dispatch($website->server, AgentAction::SetSftp, array_replace($current, [
            'enabled' => (bool) $data['enabled'],
            'shell' => $shell,
            'authorizedKeys' => $keys,
        ]), $title, $website);

        return [$job, array_values(array_filter([$event, $shellEvent]))];
    }

    /** Refuses a request for the SSH shell that the plans or the image do not allow. */
    private function refuseShell(Website $website): never
    {
        PlanFeatures::requireFor($website, 'ssh_shell');
        throw ValidationException::withMessages(['shell' => 'The SSH shell needs a built-in image of Cloudfactory.']);
    }
}
