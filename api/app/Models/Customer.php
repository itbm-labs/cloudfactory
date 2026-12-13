<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

#[Fillable([
    'branding',
    'edge_pages',
    'email',
    'name',
    'plan_id',
    'plan_ids',
    'reseller_id',
    'role',
    'suspended',
    'suspended_by',
])]
class Customer extends Model
{
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'branding' => 'array',
            'edge_pages' => 'array',
            'suspended' => 'boolean',
            'plan_ids' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function websites(): HasMany
    {
        return $this->hasMany(Website::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function networks(): HasMany
    {
        return $this->hasMany(Network::class);
    }

    public function databaseServers(): HasMany
    {
        return $this->hasMany(DatabaseServer::class);
    }

    public function mailDomains(): HasMany
    {
        return $this->hasMany(MailDomain::class);
    }

    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class);
    }

    public function dnsZones(): HasMany
    {
        return $this->hasMany(DnsZone::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'reseller_id');
    }

    protected static function booted(): void
    {
        // A customer cannot be below itself, and only a reseller has customers (docs/resellers.md).
        static::saving(function (Customer $customer) {
            if ($customer->reseller_id === null || ! $customer->isDirty('reseller_id')) {
                return;
            }
            if (static::whereKey($customer->reseller_id)->value('role') !== 'reseller') {
                throw new \LogicException('The reseller of a customer must be a reseller.');
            }
            // treeIds() has the customer itself and each customer below it.
            if ($customer->exists && in_array($customer->reseller_id, $customer->treeIds(), true)) {
                throw new \LogicException('A customer cannot be below itself.');
            }
        });
    }

    /**
     * R-07: the plans that this reseller can give to its customers, in addition to its own plan.
     * An administrator or the direct reseller sets them. For a sub-reseller, only the plans that
     * its reseller can still give count, at each level (docs/resellers.md#plans).
     *
     * @return list<string>
     */
    public function allowedPlanIds(): array
    {
        $ids = $this->plan_ids ?? [];
        if ($this->reseller_id !== null && $ids !== []) {
            // From the top down: each reseller gives its own plan, the allowed plans that its
            // reseller can still give, and the plans that it made. ancestors() stops at a loop.
            $line = $this->ancestors()->reverse()->values();
            $made = Plan::whereIn('reseller_id', $line->pluck('id'))->get(['id', 'reseller_id'])->groupBy('reseller_id');
            $givable = null;
            foreach ($line as $reseller) {
                $allowed = [$reseller->plan_id, ...($givable === null ? ($reseller->plan_ids ?? []) : array_intersect($reseller->plan_ids ?? [], $givable))];
                $givable = [...$allowed, ...($made->get($reseller->id)?->pluck('id')->all() ?? [])];
            }
            $ids = array_intersect($ids, $givable ?? []);
        }

        return array_values(array_unique([$this->plan_id, ...$ids]));
    }

    /**
     * The plans that this reseller can give to the customers below it and to their websites:
     * the plans of allowedPlanIds(), and the plans that the reseller made.
     *
     * @return list<string>
     */
    public function givablePlanIds(): array
    {
        return array_values(array_unique([...$this->allowedPlanIds(), ...Plan::where('reseller_id', $this->id)->orderBy('id')->pluck('id')->all()]));
    }

    /** CF-08: suspended by itself, or through a reseller above it at any depth. */
    public function isSuspended(): bool
    {
        return $this->suspended || ($this->reseller_id !== null && $this->ancestors()->contains('suspended', true));
    }

    /**
     * Removes all tokens of the users of this customer and, for a reseller, of the users of
     * the customers below it. Then a suspension takes effect at once.
     */
    public function revokeTokens(): void
    {
        User::whereIn('customer_id', $this->treeIds())->each(fn (User $user) => $user->tokens()->delete());
    }

    /**
     * The IDs of this customer and of all the customers below it, at all depths: the customers
     * of a reseller, their customers, and so on. One recursive query. UNION keeps each customer
     * one time, so a loop of resellers in bad data cannot make the query go on forever.
     *
     * @return list<string>
     */
    public function treeIds(): array
    {
        $rows = $this->getConnection()->select(
            'WITH RECURSIVE tree_ids(id) AS ('
            .' SELECT id FROM customers WHERE id = ?'
            .' UNION'
            .' SELECT customers.id FROM customers JOIN tree_ids ON customers.reseller_id = tree_ids.id'
            .') SELECT id FROM tree_ids ORDER BY id',
            [$this->id],
        );

        return array_map(fn (object $row) => (string) $row->id, $rows);
    }

    /**
     * The resellers above this customer at all depths, nearest first: its reseller, the reseller
     * of that reseller, and so on. One recursive query. UNION keeps each customer one time, and
     * the walk stops at a customer that it found before, so a loop in bad data cannot go on
     * forever.
     *
     * @return Collection<int, Customer>
     */
    public function ancestors(): Collection
    {
        $line = static::fromQuery(
            'WITH RECURSIVE line_ids(id) AS ('
            .' SELECT id FROM customers WHERE id = ?'
            .' UNION'
            .' SELECT customers.reseller_id FROM customers JOIN line_ids ON customers.id = line_ids.id WHERE customers.reseller_id IS NOT NULL'
            .') SELECT customers.* FROM customers JOIN line_ids ON customers.id = line_ids.id',
            [$this->id],
        )->keyBy('id');
        $ancestors = new Collection;
        $seen = [$this->id => true];
        for ($id = $line->get($this->id)?->reseller_id; $id !== null && $line->has($id) && ! isset($seen[$id]); $id = $line->get($id)->reseller_id) {
            $seen[$id] = true;
            $ancestors->push($line->get($id));
        }

        return $ancestors;
    }

    /**
     * The IDs of the customers that are suspended, by themselves or through a reseller above
     * them at any depth: each suspended customer and all the customers below it. One recursive
     * query, as a subquery for whereIn() and whereNotIn(), so that no list of IDs goes into the
     * query. UNION keeps each customer one time, so a loop of resellers in bad data cannot make
     * the query go on forever.
     */
    public static function suspendedTree(): QueryBuilder
    {
        return (new static)->getConnection()->query()->select('id')->fromRaw(
            '(WITH RECURSIVE suspended_ids(id) AS ('
            .' SELECT id FROM customers WHERE suspended = ?'
            .' UNION'
            .' SELECT customers.id FROM customers JOIN suspended_ids ON customers.reseller_id = suspended_ids.id'
            .') SELECT id FROM suspended_ids) AS suspended_tree',
            [true],
        );
    }

    /**
     * The IDs of suspendedTree(). A list of many customers uses them in place of isSuspended(),
     * with one query for all the customers.
     *
     * @return list<string>
     */
    public static function suspendedTreeIds(): array
    {
        return static::suspendedTree()->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Locks the rows of the resellers above a customer, and then the row of the customer, for
     * a check of the plan limits. The caller runs it in a transaction. Each request locks from
     * the top of the tree down. Thus all requests lock the rows of a tree in the same order, and
     * two requests cannot wait for each other at the same time (a deadlock). Gives the customer
     * with its plan.
     *
     * The first reads have no lock. This needs the isolation level READ COMMITTED, the default
     * of PostgreSQL: then the counts after the locks see the rows that the previous holder of
     * the locks wrote. SQLite locks the whole database for a write. The panel uses only these
     * two engines. With REPEATABLE READ (the default of MySQL and MariaDB), the first read
     * fixes the snapshot of the transaction, and two requests can pass a limit at the same time.
     */
    public static function lockForLimits(string $id): self
    {
        $customer = static::findOrFail($id);
        foreach ($customer->ancestors()->reverse() as $reseller) {
            static::whereKey($reseller->id)->lockForUpdate()->first();
        }

        return static::with('plan')->lockForUpdate()->findOrFail($id);
    }
}
