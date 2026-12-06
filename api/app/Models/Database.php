<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['website_id', 'engine', 'name', 'size_bytes', 'number', 'key_count', 'database_server_id', 'extensions'])]
class Database extends Model
{
    use HasUlids;

    /** The engines of a database server. */
    public const ENGINES = ['mariadb', 'postgresql', 'valkey'];

    /**
     * The engines with SQL. A backup has a dump of each of their databases, and a staging copy
     * copies them. A user of these engines can have access to more than one database.
     */
    public const SQL_ENGINES = ['mariadb', 'postgresql'];

    /**
     * Valkey: a database is one database number of a Valkey database server of its customer,
     * with one user that has the name of the database. A backup and a staging copy do not
     * include its data.
     */
    public const VALKEY = 'valkey';

    /** PostgreSQL only: the extensions that the user turned on (DatabaseExtensions). */
    protected $attributes = ['extensions' => '[]'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'key_count' => 'integer', 'size_bytes' => 'integer', 'extensions' => 'array'];
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /** The database server of the customer of the website that has the database. */
    public function databaseServer(): BelongsTo
    {
        return $this->belongsTo(DatabaseServer::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(DatabaseUser::class, 'database_grants')->withPivot('privileges');
    }
}
