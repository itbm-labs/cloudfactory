<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\Server;

/**
 * The spam filter, the outbound relay, the virus scan and the sending limit of the mail server
 * of a server. An administrator sets them. The panel keeps them in "mail_settings" of the
 * server, and the password of the relay encrypted in "mail_relay_password". The job record does
 * not have the password: the panel adds it each time that it sends the job (passwordFor).
 *
 * The default settings are the settings of a new mail server: the spam filter is on, a message
 * with the score 5 or more goes to the junk folder, the server refuses no message for its
 * score, the server sends each message directly to the mail server of the recipient, the virus
 * scan is off and the server has no sending limit. The virus scan is off because the scanner
 * uses about 1 GB of memory, and up to 3 GB while it examines large messages.
 *
 * "sendsPerHour" is the number of emails that all the mailboxes of the server can send together
 * in one UTC hour (0: no limit). It is not in the SetMailSettings job: SetMailLimits sends it
 * with the limits of the mail domains (MailLimits).
 */
class MailSettings
{
    public const DEFAULTS = ['spamFilter' => true, 'spamScore' => 5.0, 'rejectScore' => null, 'relay' => null, 'virusScan' => false, 'sendsPerHour' => 0];

    /** The limits of the scores and of the relay. The agent has the same limits. */
    public const MIN_SPAM_SCORE = 1;

    public const MAX_SPAM_SCORE = 50;

    public const MAX_REJECT_SCORE = 100;

    public const RELAY_PORTS = [25, 465, 587, 2525];

    /** The largest sending limit. The agent has the same limit. */
    public const MAX_SENDS_PER_HOUR = 1000000;

    /**
     * The settings of the mail server of a server.
     *
     * @return array{spamFilter: bool, spamScore: float, rejectScore: ?float, relay: ?array{host: string, port: int, username: ?string}, virusScan: bool, sendsPerHour: int}
     */
    public static function of(Server $server): array
    {
        $s = [...self::DEFAULTS, ...($server->mail_settings ?? [])];

        return [
            'spamFilter' => (bool) $s['spamFilter'],
            'spamScore' => (float) $s['spamScore'],
            'rejectScore' => $s['rejectScore'] === null ? null : (float) $s['rejectScore'],
            'relay' => is_array($s['relay']) ? [
                'host' => (string) $s['relay']['host'],
                'port' => (int) $s['relay']['port'],
                'username' => $s['relay']['username'] ?? null,
            ] : null,
            'virusScan' => (bool) $s['virusScan'],
            'sendsPerHour' => (int) $s['sendsPerHour'],
        ];
    }

    /**
     * The settings for the API. The panel never shows the password of the relay again.
     *
     * @return array<string, mixed>
     */
    public static function present(Server $server): array
    {
        $s = self::of($server);
        if ($s['relay'] !== null) {
            $s['relay']['hasPassword'] = ($server->mail_relay_password ?? '') !== '';
        }

        return $s;
    }

    /**
     * The values of a SetMailSettings job, with no password and with no sending limit.
     *
     * @param  array{spamFilter: bool, spamScore: float, rejectScore: ?float, relay: ?array{host: string, port: int, username: ?string}, virusScan: bool, sendsPerHour: int}  $settings
     * @return array<string, mixed>
     */
    public static function payload(array $settings): array
    {
        return [
            'spamFilter' => $settings['spamFilter'],
            'spamScore' => $settings['spamScore'],
            // 0: the mail server refuses no message for its score.
            'rejectScore' => $settings['rejectScore'] ?? 0,
            'relay' => $settings['relay'] === null ? null : [
                'host' => $settings['relay']['host'],
                'port' => $settings['relay']['port'],
                'username' => $settings['relay']['username'] ?? '',
            ],
            'virusScan' => $settings['virusScan'],
        ];
    }

    /**
     * A SetMailSettings job failed. The agent applies the steps in sequence, and it does not
     * undo a step that completed. The step of the job is the step that failed. The panel keeps
     * the new settings of the steps that completed, and it puts back the old settings of the
     * other steps. The virus scan always goes back: the agent undoes a virus scan that it
     * turned on, and it keeps the scanner when it cannot turn it off. The panel does not keep
     * the old password of the relay. Thus when the old relay comes back after a change of the
     * password, it has no password, and the next save asks for it. The sending limit is not in
     * the job, so it keeps its new value.
     */
    public static function failed(AgentJob $job): void
    {
        $steps = AgentAction::SetMailSettings->steps();
        $completed = fn (string $step) => $job->step > array_search($step, $steps, true);
        $new = self::of($job->server);
        $settings = [...self::DEFAULTS, ...(array) ($job->payload['revert']['mail_settings'] ?? []), 'sendsPerHour' => $new['sendsPerHour']];
        if ($completed('Set spam filter')) {
            $settings = [...$settings, 'spamFilter' => $new['spamFilter'], 'spamScore' => $new['spamScore'], 'rejectScore' => $new['rejectScore']];
        }
        $update = [];
        if ($completed('Set outbound relay')) {
            $settings['relay'] = $new['relay'];
        } elseif ($job->payload['revert']['relayPasswordChanged'] ?? false) {
            $update['mail_relay_password'] = null;
        }
        $job->server->update([...$update, 'mail_settings' => $settings]);
    }

    /**
     * The relay of a SetMailSettings job with its current password.
     *
     * @return array<string, mixed>
     */
    public static function passwordFor(AgentJob $job): array
    {
        $relay = $job->payload['relay'] ?? null;
        if ($job->action !== AgentAction::SetMailSettings || ! is_array($relay) || ($relay['username'] ?? '') === '') {
            return [];
        }

        return ['relay' => [...$relay, 'password' => (string) ($job->server->mail_relay_password ?? '')]];
    }
}
