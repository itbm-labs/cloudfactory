<?php

namespace App\Enums;

/**
 * The role of a user in the team of an account. The kind of the account (Role) gives the
 * console: provider (administrator), reseller or owner. The team role gives the scopes of the
 * sign-in session of the user inside that console (docs/security.md#team-roles). A manager has
 * all scopes, as each user had before team roles.
 */
enum TeamRole: string
{
    case Manager = 'manager';
    case Support = 'support';
    case Operator = 'operator';
    case Collaborator = 'collaborator';
    case Viewer = 'viewer';

    /** The scopes that each user can have, whatever the role: the API tokens and the own email preferences of the user. */
    private const PERSONAL = ['tokens:read', 'tokens:write'];

    public function label(): string
    {
        return match ($this) {
            self::Manager => 'Manager',
            self::Support => 'Support',
            self::Operator => 'Operator',
            self::Collaborator => 'Collaborator',
            self::Viewer => 'Viewer',
        };
    }

    /** What a user with the role does, for the team page. */
    public function description(): string
    {
        return match ($this) {
            self::Manager => 'Sees and changes all. Adds and removes team members.',
            self::Support => 'Helps the customers: changes their websites, email, DNS, databases, backups and users. Does not change the settings of the panel, the servers or the team.',
            self::Operator => 'Changes the servers, the storage and the images. Reads the customers and their websites.',
            self::Collaborator => 'Changes the websites, the databases and the backups. Reads the DNS, the email and the storage. Does not see the users or the team.',
            self::Viewer => 'Reads all. Changes nothing.',
        };
    }

    /** True when a user in an account of this kind can have the role. */
    public function allowedFor(Role $kind): bool
    {
        return in_array($this, self::for($kind), true);
    }

    /** @return list<self> The roles that a user in an account of this kind can have. */
    public static function for(Role $kind): array
    {
        return match ($kind) {
            Role::Administrator => [self::Manager, self::Support, self::Operator, self::Viewer],
            Role::Reseller => [self::Manager, self::Support, self::Viewer],
            Role::Owner => [self::Manager, self::Collaborator, self::Viewer],
        };
    }

    /**
     * The scopes of the sign-in session of a user with this role.
     *
     * @return list<string>
     */
    public function scopes(Role $kind): array
    {
        $all = config('cloudfactory.scopes');
        $areas = fn (array $areas, string $access = 'read,write') => array_merge(...array_map(
            fn (string $area) => array_map(fn (string $a) => "{$area}:{$a}", explode(',', $access)),
            $areas,
        ));
        $scopes = match ($this) {
            self::Manager => $all,
            // The staff of a provider or a reseller who help the customers. They do not change
            // the settings of the panel, the staff or the plugins.
            self::Support => [
                ...$areas(['backups', 'customers', 'databases', 'dns', 'mail', 'users', 'websites']),
                ...$areas(['audit', 'images', 'notifications', 'servers', 'storage'], 'read'),
            ],
            // The staff of a provider who operate the servers and the images.
            self::Operator => [
                ...$areas(['images', 'servers', 'storage']),
                ...$areas(['audit', 'backups', 'customers', 'databases', 'notifications', 'packs', 'websites'], 'read'),
            ],
            // A person who works on the websites of an owner, for example a freelancer.
            self::Collaborator => [
                ...$areas(['backups', 'databases', 'websites']),
                ...$areas(['dns', 'mail', 'storage'], 'read'),
            ],
            // A person who reads and changes nothing.
            self::Viewer => array_values(array_filter($all, fn (string $s) => str_ends_with($s, ':read') && $s !== 'exports:read')),
        };

        // Only the scopes that the panel has, in the order of the configuration.
        return array_values(array_intersect($all, array_unique([...$scopes, ...self::PERSONAL])));
    }
}
