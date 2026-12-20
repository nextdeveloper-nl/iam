<?php

namespace NextDeveloper\IAM\Services\Authentication;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NextDeveloper\Commons\Helpers\RandomHelper;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Database\OAuthModels\OauthAccessTokens;
use NextDeveloper\IAM\Database\OAuthModels\OauthAuthCodes;
use NextDeveloper\IAM\Database\OAuthModels\OauthClients;
use NextDeveloper\IAM\Database\OAuthModels\OauthRefreshTokens;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Exceptions\OAuthExceptions;
use NextDeveloper\IAM\Helpers\UserHelper;

class AccessTokenService
{
    /** Token name prefix of a token issued by an AI agent owner switch (#1306): 'ai-switch:<iam_user_id of who switched>'. */
    public const SWITCH_TOKEN_PREFIX = 'ai-switch:';

    /**
     * Exchanges an authorization code for an access token.
     *
     * The token belongs to the client the code was issued for (the client of the session the
     * user signed in through). The caller identifies itself with either that session id or that
     * client id - the panel sends the client id, session based clients send the session - and a
     * caller that names a different client gets nothing. A code is spent by the exchange and is
     * only accepted inside its expiry window.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, expires_at: string, refresh_token: string, scope: string}
     * @throws OAuthExceptions
     */
    public static function getAccessTokenFromAuthCode($sessionOrClientId, $authCode) : array
    {
        if(!is_string($authCode) || !Str::isUuid($authCode))
            throw OAuthExceptions::authCodeNotValid();

        $authCode = OauthAuthCodes::where('id', $authCode)
            ->where('revoked', false)
            ->where('expires_at', '>', Carbon::now())
            ->first();

        if(!$authCode)
            throw OAuthExceptions::authCodeNotValid();

        if(!self::isIssuedTo($authCode->client_id, $sessionOrClientId))
            throw OAuthExceptions::clientNotAvailable();

        $client = OauthClients::where('id', $authCode->client_id)
            ->where('revoked', false)
            ->first();

        if(!$client)
            throw OAuthExceptions::clientNotAvailable();

        $user = Users::withoutGlobalScope(AuthorizationScope::class)
            ->where('id', $authCode['user_id'])
            ->first();

        if(!$user)
            throw OAuthExceptions::userNotFound();

        // #1306: the code of an AI agent is only valid when it was issued by the owner switch. Who switched
        // is recorded on the token (name) so the switch back knows whom to return to.
        $switchedBy = null;

        if($user->isAiAgent()) {
            $codeContext = Cache::get('auth-code:' . $authCode->id);

            if(empty($codeContext['switched_by_iam_user_id'])) {
                throw OAuthExceptions::authCodeNotValid('AI agents can not sign in.');
            }

            // 'ai-switch:<who switched>:<token id they switched with>'
            $switchedBy = (int) $codeContext['switched_by_iam_user_id'] . ':' . ($codeContext['switched_by_token_id'] ?? '');
        }

        //  Spending the code before the token exists, and only if nobody else spent it first, so two
        //  concurrent exchanges of the same code cannot both succeed.
        $isSpent = OauthAuthCodes::where('id', $authCode->id)
            ->where('revoked', false)
            ->update(['revoked' => true]);

        if(!$isSpent)
            throw OAuthExceptions::authCodeNotValid();

        $validUntilSeconds = (int) config('iam.oauth.token_valid_until');

        $accessToken = self::getUniqueAccessToken();
        $expiresAt = Carbon::now()->addSeconds($validUntilSeconds);
        $expires = $expiresAt->toDateTimeString();

        $fingerprint = $authCode['fingerprint'];
        $fingerprint = (is_string($fingerprint) ? json_decode($fingerprint, true) : $fingerprint) ?: [];

        $token = OauthAccessTokens::create([
            'id'        =>  $accessToken,
            'user_id'   =>  $user->id,
            'client_id' =>  $client->id,
            'scopes'    =>  $authCode['scopes'],
            'revoked'   =>  0,
            'name'      =>  $switchedBy ? self::SWITCH_TOKEN_PREFIX . $switchedBy : null,

            'user_agent'            =>  array_key_exists('user_agent', $fingerprint) ? $fingerprint['user_agent'] : null,
            'ip_address'            =>  array_key_exists('ip_address', $fingerprint) ? $fingerprint['ip_address'] : null,
            'device_fingerprint'    =>  array_key_exists('fingerprint', $fingerprint) ? $fingerprint['fingerprint'] : null,
            'platform'              =>  array_key_exists('platform', $fingerprint) ? $fingerprint['platform'] : null,
            'language'              =>  array_key_exists('language', $fingerprint) ? $fingerprint['language'] : null,
            'timezone_offset'       =>  array_key_exists('timezone_offset', $fingerprint) ? $fingerprint['timezone_offset'] : null,
            'screen_color_depth'    =>  array_key_exists('screen_color_depth', $fingerprint) ? $fingerprint['screen_color_depth'] : null,

            'created_at'    =>  Carbon::now()->toDateTimeString(),
            'updated_at'    =>  Carbon::now()->toDateTimeString(),
            'expires_at'    =>  $expires
        ]);

        //  Deleting previous tokens, unless the application lets a user hold several sessions
        if(config('iam.oauth.single_session', true)) {
            $deleteKeys = OauthAccessTokens::where('user_id', $user->id)
                ->where('id', '!=', $token->id)
                ->where('client_id', $client->id)
                ->whereDate('expires_at', '>=', Carbon::now()->toDateTimeString());

            if(array_key_exists('fingerprint', $fingerprint))
                $deleteKeys = $deleteKeys->where('device_fingerprint', $fingerprint['fingerprint']);

            $deleteKeys->forceDelete();
        }

        return self::tokenResponse($token->id, $validUntilSeconds, $expiresAt, self::issueRefreshToken(
            $user->id, $client->id, $token->id, $authCode['scopes'], (string) Str::uuid()
        ), $authCode['scopes']);
    }

    /**
     * Exchanges a refresh token for a new access token and the next refresh token (RFC 6749, 6; RFC 9700, 4.14).
     *
     * A refresh token works once. Presenting one that was already used means it may have been copied, so the whole
     * family is revoked, together with the access tokens issued from it, and the user has to sign in again.
     * The scope can only stay the same or narrow.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, expires_at: string, refresh_token: string, scope: string}
     * @throws OAuthExceptions
     */
    public static function refreshAccessToken(?string $refreshToken, string $clientId, ?string $scope = null) : array
    {
        if(!is_string($refreshToken) || $refreshToken === '')
            throw OAuthExceptions::refreshTokenNotValid();

        $row = OauthRefreshTokens::where('token_hash', hash('sha256', $refreshToken))->first();

        if(!$row || Str::lower($row->client_id) !== Str::lower($clientId))
            throw OAuthExceptions::refreshTokenNotValid();

        if($row->revoked) {
            self::revokeFamily($row->family_id);

            throw OAuthExceptions::refreshTokenNotValid();
        }

        if(Carbon::parse($row->expires_at)->isPast())
            throw OAuthExceptions::refreshTokenNotValid();

        $granted = json_decode($row->scopes, true) ?: [];
        $requested = ($scope === null || trim($scope) === '') ? $granted : preg_split('/\s+/', trim($scope));

        if(array_diff($requested, $granted))
            throw OAuthExceptions::refreshTokenNotValid();

        $client = OauthClients::where('id', $row->client_id)->where('revoked', false)->first();
        $user = Users::withoutGlobalScope(AuthorizationScope::class)->where('id', $row->user_id)->first();

        if(!$client || !$user)
            throw OAuthExceptions::refreshTokenNotValid();

        //  Spent only if nobody else spent it first, so two concurrent refreshes cannot both succeed.
        $isSpent = OauthRefreshTokens::where('id', $row->id)->where('revoked', false)
            ->update(['revoked' => true, 'updated_at' => Carbon::now()]);

        if(!$isSpent)
            throw OAuthExceptions::refreshTokenNotValid();

        $old = OauthAccessTokens::where('id', $row->access_token_id)->first();

        $validUntilSeconds = (int) config('iam.oauth.token_valid_until');
        $expiresAt = Carbon::now()->addSeconds($validUntilSeconds);

        $token = OauthAccessTokens::create([
            'id'        =>  self::getUniqueAccessToken(),
            'user_id'   =>  $user->id,
            'client_id' =>  $client->id,
            'scopes'    =>  json_encode(array_values($requested)),
            'revoked'   =>  0,
            'account_id'    =>  $old ? $old->account_id : null,

            'user_agent'            =>  $old ? $old->user_agent : null,
            'ip_address'            =>  $old ? $old->ip_address : null,
            'device_fingerprint'    =>  $old ? $old->device_fingerprint : null,
            'platform'              =>  $old ? $old->platform : null,
            'language'              =>  $old ? $old->language : null,
            'timezone_offset'       =>  $old ? $old->timezone_offset : null,
            'screen_color_depth'    =>  $old ? $old->screen_color_depth : null,

            'created_at'    =>  Carbon::now()->toDateTimeString(),
            'updated_at'    =>  Carbon::now()->toDateTimeString(),
            'expires_at'    =>  $expiresAt->toDateTimeString()
        ]);

        //  The access token this refresh token came with is replaced.
        if($old)
            $old->delete();

        return self::tokenResponse($token->id, $validUntilSeconds, $expiresAt, self::issueRefreshToken(
            $user->id, $client->id, $token->id, json_encode(array_values($requested)), $row->family_id
        ), json_encode(array_values($requested)));
    }

    private static function tokenResponse(string $accessToken, int $validUntilSeconds, Carbon $expiresAt, string $refreshToken, $scopes) : array
    {
        $scopes = is_string($scopes) ? json_decode($scopes, true) : $scopes;

        return [
            'access_token'  =>  $accessToken,
            'token_type'    =>  'Bearer',
            'expires_in'    =>  $validUntilSeconds,
            'expires_at'    =>  $expiresAt->toIso8601String(),
            'refresh_token' =>  $refreshToken,
            'scope' =>  implode(' ', is_array($scopes) ? $scopes : [])
        ];
    }

    private static function issueRefreshToken($userId, $clientId, string $accessTokenId, $scopes, string $familyId) : string
    {
        $plain = bin2hex(random_bytes(32));

        OauthRefreshTokens::create([
            'id'                =>  (string) Str::uuid(),
            'token_hash'        =>  hash('sha256', $plain),
            'family_id'         =>  $familyId,
            'user_id'           =>  $userId,
            'client_id'         =>  $clientId,
            'access_token_id'   =>  $accessTokenId,
            'scopes'            =>  is_string($scopes) && $scopes !== '' ? $scopes : '[]',
            'revoked'           =>  false,
            'expires_at'        =>  Carbon::now()->addSeconds((int) config('iam.oauth.refresh_token_valid_until'))->toDateTimeString(),
            'created_at'        =>  Carbon::now()->toDateTimeString(),
            'updated_at'        =>  Carbon::now()->toDateTimeString(),
        ]);

        return $plain;
    }

    private static function revokeFamily(string $familyId) : void
    {
        $rows = OauthRefreshTokens::where('family_id', $familyId)->get();

        OauthAccessTokens::whereIn('id', $rows->pluck('access_token_id')->filter()->all())->delete();
        OauthRefreshTokens::where('family_id', $familyId)->update(['revoked' => true, 'updated_at' => Carbon::now()]);
    }

    /**
     * Revokes an access token. Holding the token is the authority to revoke it, and an unknown
     * token is not an error: either way the token no longer works (RFC 7009, section 2.2).
     *
     * The row is deleted rather than flagged, because the request authentication looks tokens up
     * by id and does not read `revoked`.
     */
    public static function revokeAccessToken(?string $token) : bool
    {
        if(!$token || !Str::isUuid($token))
            return false;

        return OauthAccessTokens::where('id', $token)->delete() > 0;
    }

    /**
     * Whether the caller of a code exchange names the client the code was issued to, either by
     * its id or by the sign-in session created for it.
     */
    private static function isIssuedTo(string $clientId, $sessionOrClientId) : bool
    {
        if(!is_string($sessionOrClientId) || $sessionOrClientId === '')
            return false;

        if(Str::lower($sessionOrClientId) === Str::lower($clientId))
            return true;

        $session = Cache::get('auth-session:' . $sessionOrClientId);

        if(!is_array($session))
            return false;

        $sessionClientId = $session['client_id'] ?? config('iam.oauth.default_client_id');

        return is_string($sessionClientId) && Str::lower($sessionClientId) === Str::lower($clientId);
    }

    public static function getUniqueAccessToken() : string
    {
        //  Here we are trying to find a unique ID for access token
        $foundUniqueId = false;

        $uniqueId = '';

        while(!$foundUniqueId) {
            $uniqueId = RandomHelper::uuid();

            $recordExists = OauthAccessTokens::where('id', $uniqueId)->first();

            if(!$recordExists)
                $foundUniqueId = true;
        }

        return $uniqueId;
    }

    public static function generateToken($name, $expires_at, $appName = 'My personal application')
    {
        $client = DB::table('oauth_clients')->where('user_id', UserHelper::me()->id)->first();

        if (!$client) {
            $client = self::createApplication($appName);
        } else {
            $client = $client->id;
        }

        $token = DB::table('oauth_access_tokens')->insertGetId([
            'user_id' => UserHelper::me()->id,
            'client_id' => $client,
            'name' => $name,
            'scopes' => '[]',
            'account_id'    =>  UserHelper::currentAccount()->id,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => $expires_at
        ]);

        return [
            'name' => $name,
            'token' => $token,
            'expires_at' => $expires_at
        ];
    }

    public static function createApplication($name)
    {
        return DB::table('oauth_clients')->insertGetId([
            'user_id' => UserHelper::me()->id,
            'account_id' => UserHelper::currentAccount()->id,
            'name' => $name,
            'secret' => Str::random(40),
            'personal_access_client' => 1,
            'redirect' => 'http://127.0.0.1:8000/callback',
            'created_at' => now(),
            'updated_at' => now()
        ]);
    }
}
