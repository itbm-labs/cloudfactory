<?php

return [
    // The panel calls each agent with mutual TLS (spec section 6.4, FR-1706).
    'agent' => [
        'client_certificate' => env('CF_AGENT_CLIENT_CERT', storage_path('pki/panel.crt')),
        'client_key' => env('CF_AGENT_CLIENT_KEY', storage_path('pki/panel.key')),
        // The panel keeps the certificate of each agent here (from the join request).
        'certificates' => env('CF_AGENT_CERTIFICATES', storage_path('pki/agents')),
        'timeout' => (int) env('CF_AGENT_TIMEOUT', 10),
        // Audit finding R11: a server that does not answer must not hold the queue for long.
        'connect_timeout' => (int) env('CF_AGENT_CONNECT_TIMEOUT', 3),
        // The latest agent version. Servers with an older agent show "Agent update ready".
        'latest_version' => env('CF_AGENT_LATEST', '0.1.0'),
        // For development only (CF-10): the addresses from which an agent can call the API with
        // its token and no client certificate. Keep this empty on a server. There, the agent on
        // the panel server uses the HTTPS port of the API and shows its certificate.
        'direct_addresses' => array_values(array_filter(explode(',', (string) env('CF_AGENT_DIRECT_ADDRESSES', '')))),
    ],

    // Audit finding S12: the default is the registry of the project. The panel unit sets
    // CF_REGISTRY to the registry of the installation.
    'registry' => env('CF_REGISTRY', 'ghcr.io/itbm-labs'),

    // FR-1101 and FR-1110: the release public key. The panel accepts a new tag of an official
    // image only when the tag has a good signature from this key.
    'cosign_public_key' => env('CF_COSIGN_PUBLIC_KEY', '/run/cloudfactory/cosign.pub'),

    'panel_domain' => env('CF_PANEL_DOMAIN', 'panel.cloudfactory.io'),

    // Secondary DNS: the name of the catalog zone (RFC 9432), the list of the zones that a
    // secondary DNS server can copy. Give each panel its own name when one secondary copies
    // the zones of more than one panel. No customer can make a zone with this name.
    'dns_catalog_zone' => env('CF_DNS_CATALOG_ZONE', 'catalog.cloudfactory.invalid'),

    // FR-103: passkeys. A passkey works on the panel domain and on the panel domain of each
    // reseller, with HTTPS. In development, "localhost" also accepts these HTTP origins.
    'passkeys' => [
        'local_origins' => array_values(array_filter(explode(',', (string) env('CF_PASSKEY_LOCAL_ORIGINS', 'http://localhost:5173,http://localhost:8000')))),
    ],

    // The database tool (Adminer). Each customer has one Adminer container on the panel
    // server, and the browser opens it on this domain, with one path for each customer. With
    // no value, the domain is "adminer." and the panel domain. The DNS of the domain must
    // point to the panel server. It is a sub-domain of the panel domain, so no website can
    // have it.
    'adminer' => [
        'domain' => env('CF_ADMINER_DOMAIN'),
        // Development only: the address of Adminer in place of https://<domain><path>.
        'url' => env('CF_ADMINER_URL'),
        // The time that a temporary database user for Adminer is valid.
        'minutes' => (int) env('CF_ADMINER_MINUTES', 60),
    ],

    // Plugins that the panel runs (docs/plugins.md). Each one gets the host name "<slug>." and
    // this domain, unless the administrator gives a different host name. With no value, the
    // domain is "plugins." and the panel domain. The DNS of the host names must point to the
    // server of the plugin, for example with a wildcard record "*.plugins.example.com".
    'plugins' => [
        'domain' => env('CF_PLUGINS_DOMAIN'),
    ],

    // R-14: the address of the installation script in the "Add server" command. Each GitHub
    // release has the script with its signature (docs/installation.md). With no value, the
    // panel gives the script of its own release, so that a new server gets the same release.
    // The address "releases/latest" is not sufficient: GitHub gives 404 for it when each
    // release is a pre-release.
    'install_url' => env('CF_INSTALL_URL'),
    'repository' => env('CF_REPOSITORY', 'itbm-labs/cloudfactory'),

    // Audit finding S5: the maximum number of domains of one website. Each domain starts a
    // certificate order, and Let's Encrypt limits the orders of a server.
    'domains_per_website' => (int) env('CF_DOMAINS_PER_WEBSITE', 50),

    // The certificates of the customers (docs/certificates.md): the maximum number for each
    // customer, and the ACME CA of the certificates with DNS validation. The panel makes an
    // ACME account for each directory. CF_ACME_EMAIL is optional: the CA can send notices
    // about the account to this address.
    'certificates_per_customer' => (int) env('CF_CERTIFICATES_PER_CUSTOMER', 20),
    'acme' => [
        'directory' => env('CF_ACME_DIRECTORY', 'https://acme-v02.api.letsencrypt.org/directory'),
        'email' => env('CF_ACME_EMAIL'),
    ],

    // FR-902: the default retention policy.
    'backups' => [
        'daily' => 7,
        'weekly' => 4,
        'monthly' => 6,
        // G18: the hours in which the panel keeps each scheduled backup of a website with more
        // than one backup each day.
        'hourly' => 24,
        'time' => '03:00',
        'target' => env('CF_BACKUP_TARGET', ''),
    ],

    // The import of an account from a different panel (docs/imports.md): the largest archive,
    // and the free disk space that an upload to the panel must leave.
    'imports' => [
        'max_bytes' => (int) env('CF_IMPORT_MAX_BYTES', 50 * 1024 ** 3),
        'reserve_bytes' => (int) env('CF_IMPORT_RESERVE_BYTES', 2 * 1024 ** 3),
    ],

    // Audit finding R8: the number of manual backups that the panel keeps for each website and
    // each mailbox. The retention policy above is only for the scheduled backups.
    'manual_backups' => (int) env('CF_MANUAL_BACKUPS', 10),

    // Audit finding R8: the number of days that the backups of a deleted website stay in the
    // repository. In this time, an administrator can restore them with restic.
    'deleted_website_backup_days' => (int) env('CF_DELETED_WEBSITE_BACKUP_DAYS', 30),

    // The number of days that the backups of a removed mailbox stay in the repository.
    'deleted_mailbox_backup_days' => (int) env('CF_DELETED_MAILBOX_BACKUP_DAYS', 30),

    // Audit finding F09: administrators and resellers must turn on TOTP before they can work in
    // a sign-in session. Set CF_REQUIRE_TOTP=false only for development or a demonstration.
    'require_totp' => filter_var(env('CF_REQUIRE_TOTP', true), FILTER_VALIDATE_BOOL),

    // Account exports (docs/account-export.md). The panel keeps the archives in this directory.
    // On a server it is /data/exports, on the volume of the panel. The panel refuses a part of
    // an export when the disk has less free space than "reserve_bytes" or 5% of the disk.
    'exports' => [
        'path' => env('CF_EXPORT_PATH', storage_path('app/exports')),
        // The number of days that the panel keeps an archive.
        'days' => (int) env('CF_EXPORT_DAYS', 7),
        // The number of archives that the panel keeps for each account.
        'keep' => (int) env('CF_EXPORT_KEEP', 3),
        'reserve_bytes' => (int) env('CF_EXPORT_RESERVE_BYTES', 2 * 1024 ** 3),
        // The time that a download link is valid.
        'link_minutes' => (int) env('CF_EXPORT_LINK_MINUTES', 10),
    ],

    // FR-104: the scopes that an API token can have.
    'scopes' => [
        'websites:read', 'websites:write',
        'databases:read', 'databases:write',
        // The storage instances of the customers, and later their buckets and keys.
        'storage:read', 'storage:write',
        'backups:read', 'backups:write',
        'mail:read', 'mail:write',
        'dns:read', 'dns:write',
        'servers:read', 'servers:write',
        'images:read', 'images:write',
        'customers:read', 'customers:write',
        // Audit finding B5: a token with users:write can make users and reset passwords for
        // customers, and thus get the access of those users. It cannot change administrators.
        'users:read', 'users:write',
        'audit:read',
        // Email notifications: the preferences of the user, the sent emails, and for
        // administrators and resellers the SMTP server and the templates.
        'notifications:read', 'notifications:write',
        // CF-02: only a token with this scope, or a session token, can see and change tokens.
        'tokens:read', 'tokens:write',
        // Only an administrator can install plugins. A plugin cannot have this scope.
        'plugins:read', 'plugins:write',
        // Only an administrator can install packs. A plugin cannot have this scope.
        'packs:read', 'packs:write',
        // An export has the environment variables of all websites of the account. A plugin
        // cannot have this scope.
        'exports:read', 'exports:write',
        // The settings of the panel that apply to all customers: plans, the default brand, the
        // backup policy, the secondary DNS servers and the single sign-on providers. Only a
        // manager of the provider has it (App\Enums\TeamRole).
        'platform:read', 'platform:write',
        // The members of the team of the own account of the user, and their roles.
        'team:read', 'team:write',
    ],
];
