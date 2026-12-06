<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/**
 * The owner can turn on the SSH shell of a website (docs/security.md#the-ssh-shell): a shell,
 * commands such as rsync and Git, and SFTP, in the container of the website. A new feature is
 * off by default, because no plan had an SSH shell before it.
 */
final class SshShell extends PlanSwitch
{
    public function key(): string
    {
        return 'ssh_shell';
    }

    public function label(): string
    {
        return 'SSH shell';
    }

    public function noun(): string
    {
        return 'the SSH shell';
    }

    public function description(): string
    {
        return 'The owner can turn on SSH access to a shell, to commands such as rsync, Git, Composer and WP-CLI, and to SFTP in the container of a website.';
    }

    public function default(): bool
    {
        return false;
    }
}
