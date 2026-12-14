<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The RSA key pair that signs AI connections' tokens, when the environment
 * supplies none. There is one row, written by `OAuthKeyStore`. The private
 * key is encrypted with the application key, so a backup holds it safely
 * and restoring the backup keeps every connection signed in.
 *
 * @property int $id
 * @property string $private_key
 * @property string $public_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['private_key', 'public_key'])]
class OAuthSigningKey extends Model
{
    /**
     * The key of the one row.
     */
    public const int SINGLETON_ID = 1;

    protected $table = 'oauth_signing_keys';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'private_key' => 'encrypted',
        ];
    }
}
