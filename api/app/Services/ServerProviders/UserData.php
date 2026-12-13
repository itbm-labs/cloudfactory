<?php

namespace App\Services\ServerProviders;

use App\Http\Controllers\Api\ServerController;
use App\Services\PanelCertificate;
use Carbon\CarbonInterface;

/**
 * The cloud-init user data of a new server at a provider: a shell script that installs
 * Cloudfactory and joins the panel. It is the join command of the page Servers, with the token
 * in the environment of the install script and not in its arguments (install.sh finding I1-11).
 *
 * The script has a join token. The panel never logs it, keeps it or gives it back. cloud-init
 * runs the script one time, as root.
 */
class UserData
{
    public static function script(#[\SensitiveParameter] string $token, CarbonInterface $expiresAt, string $name, array $roles): string
    {
        $domain = (string) config('cloudfactory.panel_domain');
        $pin = PanelCertificate::current()['caSha256'];
        $join = 'CF_JOIN_TOKEN='.self::quote($token).' sh /root/cloudfactory-install.sh --join - --panel '.self::quote("https://{$domain}")
            .($pin ? ' --panel-ca-sha256 '.self::quote($pin) : '')
            .' --name '.self::quote($name).' --roles '.self::quote(implode(',', $roles));

        return implode("\n", [
            '#!/bin/sh',
            "# Cloudfactory: installs Cloudfactory on this server and joins the panel {$domain} as {$name}.",
            '# The join token below works one time, until '.$expiresAt->toIso8601String().'.',
            'set -eu',
            'export DEBIAN_FRONTEND=noninteractive',
            '# On the first boot, apt-daily or unattended-upgrades can hold the apt lock. Wait up to 10 minutes.',
            'i=0',
            "while pgrep -x 'apt|apt-get|dpkg|unattended-upgr' >/dev/null 2>&1 && [ \"\$i\" -lt 120 ]; do i=\$((i + 1)); sleep 5; done",
            "printf 'DPkg::Lock::Timeout \"600\";\\n' > /etc/apt/apt.conf.d/50cloudfactory-lock",
            'if ! command -v curl >/dev/null 2>&1 || ! command -v openssl >/dev/null 2>&1; then',
            "\tapt-get update -q",
            "\tapt-get install -y -q curl ca-certificates openssl",
            'fi',
            "curl -fsSL --proto '=https' --tlsv1.2 --retry 5 --retry-delay 10 --retry-all-errors -o /root/cloudfactory-install.sh ".self::quote(ServerController::installUrl()),
            $join,
            'rm -f /root/cloudfactory-install.sh /etc/apt/apt.conf.d/50cloudfactory-lock',
        ])."\n";
    }

    /** A value in single quotes for sh. */
    private static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
