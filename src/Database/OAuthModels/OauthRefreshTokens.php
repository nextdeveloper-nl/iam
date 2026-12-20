<?php

namespace NextDeveloper\IAM\Database\OAuthModels;

use Illuminate\Database\Eloquent\Model;

/**
 * A refresh token. Only the SHA-256 of the token is stored (see schemas/oauth_refresh_tokens.sql).
 */
class OauthRefreshTokens extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'oauth_refresh_tokens';

    protected $guarded = [];
}
