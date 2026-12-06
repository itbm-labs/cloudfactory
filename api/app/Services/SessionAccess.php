<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Plan;
use App\Models\TerminalSession;
use App\Models\Website;
use App\Plans\PlanFeatures;

/**
 * The checks of a session in the container of a website: the web terminal (FR-802) and the SSH
 * shell (docs/security.md#the-ssh-shell). The panel checks an SSH session when the agent asks to
 * open it, and each session again at each report of the agent. A refusal of a report closes the
 * session: thus a change of the plan, a suspension or a stop closes the open sessions.
 */
final class SessionAccess
{
    /**
     * True when the image of the website can have the SSH shell: a built-in image of
     * Cloudfactory. A pack image and a custom image can have no SFTP server and no rsync.
     */
    public static function imageAllowsShell(Website $website): bool
    {
        $image = $website->image;

        return $image !== null && ! $image->custom && $image->pack_id === null;
    }

    /**
     * True when the plans and the image of the website allow the SSH shell. $plan replaces the
     * plan of the website, for a change of the plan.
     */
    public static function allowsShell(Website $website, ?Plan $plan = null): bool
    {
        return PlanFeatures::allows($website, 'ssh_shell', $plan) && self::imageAllowsShell($website);
    }

    /**
     * True when the website keeps its SSH shell: the plan of the website and the image allow
     * it. The plan of the reseller does not count. When that plan loses the switch, the
     * websites keep the shell, and the panel refuses their sessions (sshRefusal). $plan replaces
     * the plan of the website, for a change of the plan.
     */
    public static function keepsShell(Website $website, ?Plan $plan = null): bool
    {
        return (($plan ?? $website->plan)?->allows('ssh_shell') ?? true) && self::imageAllowsShell($website);
    }

    /**
     * The reason why an SSH session of the website cannot open or continue, or null. $mode is a
     * value of TerminalSession::MODES. SFTP does not need the plan switch, because a website with
     * no SSH shell has SFTP too.
     */
    public static function sshRefusal(Website $website, string $mode): ?string
    {
        return match (true) {
            ! $website->sftp_enabled || ! $website->sftp_shell => 'The SSH shell of this website is off. Turn it on in the panel.',
            ! self::imageAllowsShell($website) => 'The SSH shell needs a built-in image of Cloudfactory.',
            $mode !== 'sftp' && ! PlanFeatures::allows($website, 'ssh_shell') => 'The plan does not include the SSH shell. Ask your provider.',
            $website->customer?->isSuspended() ?? false => 'This customer is suspended.',
            $website->status !== WebsiteStatus::Running => 'The website does not run. Start it in the panel.',
            default => null,
        };
    }

    /** The reason why an open session must close, or null. */
    public static function refusal(TerminalSession $session): ?string
    {
        $website = $session->website;
        if ($session->isSsh()) {
            return self::sshRefusal($website, (string) $session->mode);
        }

        return match (true) {
            ! PlanFeatures::allows($website, 'terminal') => 'The plan does not include the web terminal. Ask your provider.',
            $website->customer?->isSuspended() ?? false => 'This customer is suspended.',
            $website->status !== WebsiteStatus::Running => 'The website does not run. Start it in the panel.',
            default => null,
        };
    }

    /**
     * Turns off the SSH shell of a website when its plan or its image does not allow it
     * (keepsShell). $plan replaces the plan of the website, for a change of the plan. The open
     * sessions close at the next report of the agent. A SetSftp job that is not complete can
     * turn the shell on, so the check uses the newest state that the panel asked for
     * (JobDispatcher::sftpPayload). Gives the job, or null when the shell stays.
     */
    public static function revokeSsh(JobDispatcher $jobs, Website $website, ?Plan $plan = null): ?AgentJob
    {
        // The old server has the website until the move ends, and the new server got the shell
        // at the start. The panel sends the change when the move ends (JobOutcome).
        if ($website->status === WebsiteStatus::Moving) {
            return null;
        }
        $sftp = JobDispatcher::sftpPayload($website);
        if (! $sftp['shell'] || self::keepsShell($website, $plan)) {
            return null;
        }

        return $jobs->dispatch($website->server, AgentAction::SetSftp, array_replace($sftp, ['shell' => false]),
            "Turn off the SSH shell of {$website->name}", $website);
    }
}
