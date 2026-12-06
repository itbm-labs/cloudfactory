<?php

namespace App\Models;

use App\Enums\Role;
use App\Enums\TeamRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'customer_id',
    'email',
    'name',
    'password',
    'plugin_id',
    'role',
    'team_role',
])]
#[Hidden(['password', 'remember_token', 'totp_secret', 'totp_last_step'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** A new user is a manager of its account, unless the request gives a different team role. */
    protected $attributes = ['team_role' => 'manager'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'team_role' => TeamRole::class,
            'limited_websites' => 'boolean',
            'totp_secret' => 'encrypted',
            'must_change_password' => 'boolean',
            'temporary_password_at' => 'datetime',
            'notification_preferences' => 'array',
        ];
    }

    /**
     * The form of an email in the panel: lower case, with no space at the start or the end.
     * With one form, "Ann@example.com" and "ann@example.com" are one account with one sign-in
     * lock (adversarial review, finding A1-02).
     */
    public static function normalEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** The panel keeps each email in its normal form. */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : self::normalEmail($value));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** FR-103: the passkeys of the user. */
    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class);
    }

    /** Single sign-on: the accounts of identity providers that the user connected. */
    public function identities(): HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    /** The user of a plugin. Nobody signs in as this user. Only the token of the plugin uses it. */
    public function isPlugin(): bool
    {
        return $this->plugin_id !== null;
    }

    public function isAdministrator(): bool
    {
        return $this->role === Role::Administrator;
    }

    /**
     * The scopes of a sign-in session of this user: the scopes of its team role.
     *
     * @return list<string>
     */
    public function sessionScopes(): array
    {
        $scopes = $this->team_role->scopes($this->role);
        if (! $this->limited_websites) {
            return $scopes;
        }

        // A member with a list of websites works only on those websites (EnsureWebsiteList).
        return array_values(array_filter($scopes, fn (string $scope) => in_array(strstr($scope, ':', true), self::WEBSITE_LIST_AREAS, true)));
    }

    /** The scope areas of a member with a list of websites. */
    public const WEBSITE_LIST_AREAS = ['backups', 'databases', 'tokens', 'websites'];

    /** The websites of a member with a list of websites (limited_websites). */
    public function websites(): BelongsToMany
    {
        return $this->belongsToMany(Website::class, 'user_websites');
    }

    /**
     * The IDs of the websites that this user can see, when the user has a list of websites.
     * Null means all websites of the customers that the user can see.
     *
     * @return list<string>|null
     */
    public function visibleWebsiteIds(): ?array
    {
        if (! $this->limited_websites) {
            return null;
        }

        return $this->websites()->where('websites.customer_id', $this->customer_id)->pluck('websites.id')->all();
    }

    /**
     * True when the user can see the website. A user with a list of websites sees no event of
     * the account that is not about one of its websites.
     */
    public function seesWebsite(?Website $website): bool
    {
        return ! $this->limited_websites || ($website !== null && in_array($website->id, $this->visibleWebsiteIds() ?? [], true));
    }

    /**
     * The customer IDs that this user can see. Null means all customers.
     *
     * @return list<string>|null
     */
    public function visibleCustomerIds(): ?array
    {
        if ($this->isAdministrator()) {
            return null;
        }
        if ($this->role === Role::Reseller) {
            // The reseller, its customers and the customers below them, at all depths.
            return $this->customer?->treeIds() ?? [];
        }

        return [$this->customer_id];
    }

    /** CF-08: the user belongs to a suspended customer, or to a customer of a suspended reseller. */
    public function isSuspended(): bool
    {
        return $this->customer_id !== null && ($this->customer?->isSuspended() ?? false);
    }

    public function canSeeCustomer(?string $customerId): bool
    {
        $ids = $this->visibleCustomerIds();

        return $ids === null || in_array($customerId, $ids, true);
    }
}
