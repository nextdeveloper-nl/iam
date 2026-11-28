<?php

namespace NextDeveloper\IAM\Services;

use Helpers\InvoiceHelper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use NextDeveloper\Accounting\Helpers\AccountingHelper;
use NextDeveloper\Commons\Database\Models\Countries;
use NextDeveloper\Commons\Database\Models\Domains;
use NextDeveloper\Commons\Exceptions\CannotCreateModelException;
use NextDeveloper\Commons\Helpers\MetaHelper;
use NextDeveloper\Commons\Helpers\StateHelper;
use NextDeveloper\Events\Services\Events;
use NextDeveloper\I18n\Helpers\i18n;
use NextDeveloper\IAM\Database\Filters\AccountsQueryFilter;
use NextDeveloper\IAM\Database\Models\Accounts;
use NextDeveloper\IAM\Database\Models\AccountTypes;
use NextDeveloper\IAM\Database\Models\AccountUsers;
use NextDeveloper\IAM\Database\Models\UserAccounts;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Events\Accounts\AccountsUpdatedEvent;
use NextDeveloper\IAM\Exceptions\UnauthorizedException;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\IAM\Services\AbstractServices\AbstractAccountsService;

/**
 * This class is responsible from managing the data for Accounts
 *
 * Class AccountsService.
 *
 * @package NextDeveloper\IAM\Database\Models
 */
class AccountsService extends AbstractAccountsService
{

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE
    /**
     * Custom get function for Accounts
     *
     * @param AccountsQueryFilter|null $filter
     * @param array $params
     * @return \Illuminate\Database\Eloquent\Collection|\Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public static function get(?AccountsQueryFilter $filter = null, array $params = []): \Illuminate\Database\Eloquent\Collection|\Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $model = Accounts::filter($filter)
            ->where('iam_user_id', UserHelper::me()->id);

        return $model->paginate();
    }

    public static function update($id, array $data): Accounts
    {
        $account = Accounts::where('uuid', $id)->first();

        if(!$account) {
            throw new UnauthorizedException('You are not the owner of this account or you dont ' .
                'have the privilege to update this account. Therefore you cannot ' .
                'update the account information. Only the account owner can update this information. ' .
                'Please reach to the account owner');
        }

        //  Panel "Domains" tab sends a plain domain NAME when the account has no domain yet.
        //  We resolve it to a common_domains row, creating one if it does not exist, and apply
        //  the resolved integer id AFTER the uuid-based block below (which expects a uuid). The
        //  domain is attached even if owned by another account (shared domain).
        $resolvedDomainId = null;
        if(array_key_exists('domain_name', $data) && $data['domain_name']) {
            $domain = Domains::withoutGlobalScope(AuthorizationScope::class)
                ->where('name', $data['domain_name'])
                ->first();

            if($domain) {
                //  A domain belongs to a single account (iam_accounts.common_domain_id is unique).
                //  If it is already claimed by another account, we cannot attach it here.
                if($domain->iam_account_id && $domain->iam_account_id != $account->id) {
                    throw new UnauthorizedException('This domain is already claimed by another ' .
                        'organization and cannot be used for your account.');
                }

                if(!$domain->iam_account_id) {
                    $domain->updateQuietly(['iam_account_id' => $account->id]);
                }
            } else {
                $domain = Domains::create([
                    'name'              =>  $data['domain_name'],
                    'iam_account_id'    =>  $account->id,
                    'is_active'         =>  true,
                ]);
            }

            $resolvedDomainId = $domain->id;
        }

        unset($data['domain_name']);

        //  Here we are checking if according to the configuration of the system, the user can change the domain or not.
        $canChangeDomain = MetaHelper::get(
            $account,
            'can_change_domain',
            config('iam.configuration.iam_accounts.can_change_domain')
        );

        //  If we are getting common_domain_id from the request, we are trying to find our how we should act
        if(array_key_exists('common_domain_id', $data)) {
            $existingDomain = Domains::withoutGlobalScope(AuthorizationScope::class)
                ->where('uuid', $data['common_domain_id'])
                ->first();

            if($existingDomain) {
                if(!$existingDomain->iam_account_id) {
                    $existingDomain->updateQuietly(['iam_account_id', $account->id]);
                    $data['common_domain_id'] = $existingDomain->id;
                }
                else {
                    //  If the owner of the domain is not this account
                    if($existingDomain->iam_account_id != UserHelper::currentAccount()->id) {
                        throw new UnauthorizedException('Cannot update this account with the given domain, ' .
                            'because the ownership of the domain is on some other account.');
                    }
                }
            }
        }

        //  Apply the domain resolved from a typed domain name (integer id), bypassing the
        //  uuid-based block above so a foreign-owned domain can still be attached (shared).
        if($resolvedDomainId !== null) {
            $data['common_domain_id'] = $resolvedDomainId;
        }

        //  For temporary time only.
        unset($data['tags']);

        //  If we are getting tags as string, we will convert it to text array
        if(array_key_exists('tags', $data)) {
            if(!is_array($data['tags'])) {
                try {
                    $tags = json_encode($data['tags']);
                    $data['tags']   = $tags;
                } catch (\Exception) {}
            } else {
                $data['tags'] = explode(',', $data['tags']);
            }
        }

        if(count($data) == 0) {
            return $account;
        }

        if(class_exists(\NextDeveloper\Accounting\Database\Models\Accounts::class)) {
            $accountingAccount = AccountingHelper::getAccountingAccount($account->id);

            if($accountingAccount) {
                $hasInvoice = InvoiceHelper::hasInvoice($accountingAccount);

                if($hasInvoice && array_key_exists('common_country_id', $data)) {
                    Log::info(__METHOD__ . '| Not updating the country of the account because ' .
                        'it has invoices. Please contact support to change the country of the account.');

                    StateHelper::setState(
                        obj: $account,
                        stateName: 'country',
                        value: 'cannot_change_country',
                        objectState: StateHelper::STATE_ERROR,
                        reason: 'Cannot change country of the account because it has invoices. ' .
                            'Please contact support to change the country of the account.'
                    );

                    unset($data['common_country_id']);
                }
            }
        }

        $account = parent::update($id, $data);

        //  If a domain is set and same-domain join is enabled, (re)attach matching-domain users.
        if($account->common_domain_id && $account->allow_same_domain_join) {
            Events::fire('same-domain-join-activated:NextDeveloper\IAM\Accounts', $account->fresh());
        }

        return $account;
    }

    public static function create(array $data) : Accounts
    {
        $accountType = null;

        if(!array_key_exists('iam_user_id', $data)) {
            $user = UserHelper::me();

            if(!$user) {
                throw new CannotCreateModelException('I cannot create account without a user. Please provide a user or first create a user.');
            }

            $data['iam_user_id']   =  $user->id;
        }

        if(!array_key_exists('iam_account_type_id', $data)) {
            $accountType = AccountTypes::withoutGlobalScopes()->where('name', 'Corporate')->first();

            $data['iam_account_type_id'] = $accountType->id;
        } else {
            $accountType = AccountTypes::withoutGlobalScopes()->where('uuid', $data['iam_account_type_id'])->first();
        }

        if($accountType->name == 'Team') {

        }

        $account = parent::create($data);

        $userId = $data['iam_user_id'];
        if (\Illuminate\Support\Str::isUuid($userId)) {
            $userId = Users::withoutGlobalScope(\NextDeveloper\IAM\Database\Scopes\AuthorizationScope::class)
                ->where('uuid', $userId)
                ->value('id');
        }

        DB::table('iam_account_user')->insert([
            'iam_user_id'       =>  $userId,
            'iam_account_id'    =>  $account->id,
            'is_active'         =>  false,
            'session_data'      =>  null
        ]);

        return $account;
    }

    /**
     * Returns the non-login placeholder user that owns unclaimed accounts, creating it on first use.
     *
     * Unclaimed accounts must not have a NULL owner: AnonymousRole exposes rows whose
     * iam_user_id is NULL to unauthenticated callers. The placeholder is tracked by UUID in meta
     * stored on the Leo system user, never found by email, because user emails are neither unique
     * nor editable-safe (createWithoutAccount() would return any existing user with that email).
     * It is created with a random undeliverable .invalid address, no password and no memberships.
     * A lock keeps concurrent workers from creating two.
     *
     * @return Users
     */
    public static function getUnclaimedOwner() : Users
    {
        $resolve = function () {
            $stored = MetaHelper::get(UserHelper::getLeoOwner(), 'unclaimed_owner_id');
            $uuid   = is_array($stored) ? ($stored['uuid'] ?? null) : null;

            return $uuid
                ? Users::withoutGlobalScope(AuthorizationScope::class)->where('uuid', $uuid)->first()
                : null;
        };

        $user = $resolve();

        if($user) {
            return $user;
        }

        return Cache::lock('iam:unclaimed-owner', 30)->block(30, function () use ($resolve) {
            // Another worker may have created it while we waited for the lock.
            $user = $resolve();

            if($user) {
                return $user;
            }

            // Random address guarantees a brand new row, never a pre-registered user.
            $user = UsersService::createWithoutAccount([
                'name'  => 'Unclaimed leads',
                'email' => 'unclaimed-' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(24)) . '@plusclouds.invalid',
            ]);

            MetaHelper::set(UserHelper::getLeoOwner(), 'unclaimed_owner_id', ['uuid' => $user->uuid]);

            return $user;
        });
    }

    /**
     * Creates an account owned by the unclaimed placeholder user, with no iam_account_user row.
     *
     * Used for system-created records (e.g. LeadOcean leads without a usable email) that run
     * under runAsAdmin(). create() would silently make the system user (Leo) the owner and
     * member of every such account. Here the owner is replaced with the placeholder right after
     * creation and any membership created for the acting user is removed, so the account stays
     * unclaimed until a real user is attached to it.
     *
     * @param array $data
     * @return Accounts
     */
    public static function createOwnerless(array $data) : Accounts
    {
        // The abstract service falls back to UserHelper::me() as owner; replaced below.
        unset($data['iam_user_id']);

        if(!array_key_exists('iam_account_type_id', $data)) {
            $accountType = AccountTypes::withoutGlobalScopes()->where('name', 'Corporate')->first();

            $data['iam_account_type_id'] = $accountType->id;
        }

        $account = parent::create($data);

        // Never NULL: AnonymousRole would expose NULL-owner rows to unauthenticated callers.
        Accounts::withoutGlobalScopes()
            ->where('id', $account->id)
            ->update(['iam_user_id' => self::getUnclaimedOwner()->id]);

        // Remove any membership the created-event handlers may have given to the acting user.
        DB::table('iam_account_user')
            ->where('iam_account_id', $account->id)
            ->delete();

        return $account->fresh();
    }

    /**
     *
     *
     * @param Users $user
     * @return Collection
     */
    public static function userAccounts(Users $user, $filters = null) : Collection
    {
        $userAccounts = UserAccounts::withoutGlobalScopes();

        $userAccountModel = new UserAccounts();

        if($filters == null) {
            return $userAccounts->where('iam_user_id', $user->id)->get();
        }

        $casts = $userAccountModel->getCasts();

        foreach ($filters as $key => $value) {
            if($key == 'iam_user_id' || $key == 'iam_account_id')
                continue;

            //  Request parameters that are not columns (paginate, include, per_page, ...) are not
            //  filters; looking their cast up used to fail the whole request.
            if(!array_key_exists($key, $casts))
                continue;

            if($casts[$key] == 'string')
                $userAccounts = $userAccounts->whereLike($key, '%' . $value . '%');
            else
                $userAccounts = $userAccounts->where($key, $value);
        }

        return $userAccounts->where('iam_user_id', $user->id)->orderBy('updated_at', 'desc')->get();
    }

    /**
     * The ids of the accounts the user is linked to only as a success manager: they hold nothing but
     * *-success-manager roles there and do not own the account. Such a membership exists so the scoped
     * success-manager roles have an account to live on. The customer never invited the user, so the account is
     * not one of the user's own teams and must not be offered in Switch Account or switched into (leo4#1389).
     *
     * @return array<int, int>
     */
    public static function successManagerOnlyAccountIds(Users $user) : array
    {
        $accountIds = DB::table('iam_role_user')
            ->join('iam_roles', 'iam_roles.id', '=', 'iam_role_user.iam_role_id')
            ->where('iam_role_user.iam_user_id', $user->id)
            ->groupBy('iam_role_user.iam_account_id')
            ->havingRaw("bool_and(iam_roles.name like '%success-manager')")
            ->pluck('iam_role_user.iam_account_id');

        if($accountIds->isEmpty()) {
            return [];
        }

        $ownedAccountIds = Accounts::withoutGlobalScopes()
            ->whereIn('id', $accountIds)
            ->where('iam_user_id', $user->id)
            ->pluck('id');

        return $accountIds->diff($ownedAccountIds)->map(fn($id) => (int) $id)->values()->all();
    }

    /**
     * The accounts the user can switch into: every account they are a member of, except the customer accounts
     * they are attached to only as a success manager.
     *
     * @param Users $user
     * @return Collection
     */
    public static function switchableAccounts(Users $user, $filters = null) : Collection
    {
        $hiddenAccountIds = self::successManagerOnlyAccountIds($user);

        $accounts = self::userAccounts($user, $filters);

        if(!$hiddenAccountIds) {
            return $accounts;
        }

        return $accounts
            ->reject(fn($account) => in_array((int) $account->iam_account_id, $hiddenAccountIds, true))
            ->values();
    }

    /**
     * This function creates the initial account for the given user
     *
     * @param Users $user
     * @return Accounts
     * @throws \Exception
     */
    public static function createInitialAccount(Users $user) : Accounts
    {
        if(UserHelper::masterAccount($user)) {
            return UserHelper::masterAccount($user);
        }

        $name = 'My personal account';

        $name = i18n::t($name, $user->common_language_id);

        $accountData = [
            'name'      =>  $name,
            'iam_user_id'  =>  $user->id,
            'iam_account_type_id'   =>  AccountTypes::withoutGlobalScopes()->where('name', 'Individual')->first()->id
        ];

        $account = Accounts::withoutGlobalScopes()->create($accountData);

        //  Creating the relation to state this is the master user of the account
        AccountUsers::create([
            'iam_user_id'   =>  $user->id,
            'iam_account_id'    =>  $account->id,
            'is_active'     =>  1
        ]);

        Events::fire('created:NextDeveloper\IAM\Accounts', $account);

        //  Also this means that this user has just created an account, meaning that he is registered. So we are
        //  going to fire the registered event for the user. And dispatch new user created job.
        //(new NewAccountCreated($account))->handle();

        //  We need to bypass the create method here because parent will look for uuid instead of an ID
        return $account->fresh();
    }

    public static function createAccount($accountName, Users $user) : Accounts
    {
        $accountData = [
            'name'  =>  $accountName,
            'iam_user_id'  =>  $user->id
        ];

        $account = self::create($accountData);

        return $account;
    }

//    public static function switchToAccount($accountId, $me) : Accounts
//    {
//
//    }

    /**
     * This service disables account.
     *
     * @param Accounts $accounts
     * @return Accounts
     */
    public static function disable(Accounts $accounts) : Accounts {
        $accounts->update([
            'is_active' =>   false
        ]);

        event(new AccountsUpdatedEvent($accounts));

        return $accounts->fresh();
    }

    /**
     * This service enables account.
     *
     * @param Accounts $accounts
     * @return Accounts
     */
    public static function enable(Accounts $accounts) : Accounts {
        $accounts->update([
            'is_active' =>   true
        ]);

        event(new AccountsUpdatedEvent($accounts));

        return $accounts->fresh();
    }

    public static function addUserToAccount(Users $users, Accounts $accounts)
    {
        // Look the membership up by user + account only. is_active used to be part of the lookup, so a user who was
        // already an ACTIVE member was not found, the insert hit iam_account_user_unique_index and the request failed
        // with a 500 (e.g. POST /leo/crm/users for an email that already belongs to the account). is_active is now only
        // a default for a NEW membership; an existing one is left untouched.
        //
        // The authorization scope is dropped as well: the caller (a sales person adding a customer's user) is usually
        // not a member of the target account, so the scoped lookup could not see an existing membership either and
        // ran into the same unique violation.
        AccountUsers::withoutGlobalScope(AuthorizationScope::class)->firstOrCreate(
            [
                'iam_user_id'       =>  $users->id,
                'iam_account_id'    =>  $accounts->id,
            ],
            [
                'is_active'         =>  false
            ]
        );

        return true;
    }

    public static function kickUser($id) : bool
    {
        // #1305: owners (primary or co-owner) may kick members
        if(!UserHelper::isAccountOwner())
            return false;

        $user = Users::where('uuid', $id)->first();

        if(!$user) {
            Log::error(__METHOD__ . ' | Trying to kick a user from the team but I cannot find the user :/');
            return false;
        }

        if($user->id == UserHelper::me()->id) {
            return false;
        }

        // #1305: the primary owner can never be kicked, and removing another owner is primary-owner-only
        if(UserHelper::isPrimaryOwner($user)) {
            return false;
        }

        if(UserHelper::isCoOwner($user, UserHelper::currentAccount()) && !UserHelper::isPrimaryOwner()) {
            return false;
        }

        AccountUsers::withoutGlobalScopes()->where([
            'iam_user_id'       =>  $user->id,
            'iam_account_id'    =>  UserHelper::currentAccount()->id
        ])->delete();

        // #1305: a kicked member must not keep co-owner status (or owner-derived roles) in this account
        $ownerRole = \NextDeveloper\IAM\Database\Models\Roles::withoutGlobalScopes()->where('name', 'account-owner')->first();
        if($ownerRole) {
            \NextDeveloper\IAM\Database\Models\RoleUsers::withoutGlobalScopes()
                ->where('iam_user_id', $user->id)
                ->where('iam_account_id', UserHelper::currentAccount()->id)
                ->where('iam_role_id', $ownerRole->id)
                ->delete();
        }
        self::revokeOwnerRoles($user, UserHelper::currentAccount());

        return true;
    }

    public static function fixCommonCountryId(Accounts $account) : Accounts
    {
        UserHelper::runAsAdmin(function() use($account) {
            $country = Countries::where('code', config('leo.default_country_code'))->first();

            $account->update([
                'common_country_id' => $country->id
            ]);
        });

        return $account->fresh();
    }

    /**
     * Makes a member of the current account a co-owner (#1305). Owner-only. The target must already be a
     * member of the account; assigns the account-owner role in this account only.
     *
     * @throws UnauthorizedException
     */
    public static function addCoOwner(string $userUuid) : bool
    {
        if(!UserHelper::isAccountOwner()) {
            throw new UnauthorizedException('Only an owner of the account can add owners.');
        }

        $account = UserHelper::currentAccount();
        $user = Users::withoutGlobalScopes()->where('uuid', $userUuid)->first();

        if(!$user || !self::isMemberOf($user, $account)) {
            throw new UnauthorizedException('The user is not a member of this account.');
        }

        \NextDeveloper\IAM\Services\RolesService::grantAccountOwnerRole($user, $account);

        return true;
    }

    /**
     * Revokes co-owner status (#1305). Primary-owner-only; the primary owner can not be demoted, so the account
     * always keeps at least one owner.
     *
     * @throws UnauthorizedException
     */
    public static function removeCoOwner(string $userUuid) : bool
    {
        if(!UserHelper::isPrimaryOwner()) {
            throw new UnauthorizedException('Only the primary owner can remove an owner.');
        }

        $account = UserHelper::currentAccount();
        $user = Users::withoutGlobalScopes()->where('uuid', $userUuid)->first();

        if(!$user || UserHelper::isPrimaryOwner($user, $account)) {
            throw new UnauthorizedException('The primary owner can not be removed as an owner.');
        }

        $role = \NextDeveloper\IAM\Database\Models\Roles::withoutGlobalScopes()->where('name', 'account-owner')->first();

        if($role) {
            \NextDeveloper\IAM\Database\Models\RoleUsers::withoutGlobalScopes()
                ->where('iam_user_id', $user->id)
                ->where('iam_account_id', $account->id)
                ->where('iam_role_id', $role->id)
                ->delete();
        }

        // Keep ownership-derived roles in sync: a demoted owner loses leo.register.owner_roles in this account
        self::revokeOwnerRoles($user, $account);

        return true;
    }

    /**
     * Removes leo.register.owner_roles of the user in the account (they are only ever granted to owners).
     */
    private static function revokeOwnerRoles(Users $user, Accounts $account) : void
    {
        $names = config('leo.register.owner_roles') ?: [];

        if(!$names) {
            return;
        }

        $ids = \NextDeveloper\IAM\Database\Models\Roles::withoutGlobalScopes()->whereIn('name', $names)->pluck('id');

        \NextDeveloper\IAM\Database\Models\RoleUsers::withoutGlobalScopes()
            ->where('iam_user_id', $user->id)
            ->where('iam_account_id', $account->id)
            ->whereIn('iam_role_id', $ids)
            ->delete();
    }

    /**
     * Transfers primary ownership to another member (#1305). Primary-owner-only. The previous primary owner
     * stays on as a co-owner so the account never ends up ownerless.
     *
     * @throws UnauthorizedException
     */
    public static function transferPrimaryOwnership(string $userUuid) : bool
    {
        if(!UserHelper::isPrimaryOwner()) {
            throw new UnauthorizedException('Only the primary owner can transfer ownership.');
        }

        $account = UserHelper::currentAccount();
        $old = UserHelper::me();
        $new = Users::withoutGlobalScopes()->where('uuid', $userUuid)->first();

        if(!$new || $new->id == $old->id || !self::isMemberOf($new, $account)) {
            throw new UnauthorizedException('The new owner must be another member of this account.');
        }

        Accounts::withoutGlobalScopes()->where('id', $account->id)->update(['iam_user_id' => $new->id]);

        $role = \NextDeveloper\IAM\Services\RolesService::getRole(new \NextDeveloper\IAM\Authorization\Roles\AccountOwnerRole());
        \NextDeveloper\IAM\Services\RolesService::grantAccountOwnerRole($old, $account);

        // The new primary owner no longer needs a co-owner row
        \NextDeveloper\IAM\Database\Models\RoleUsers::withoutGlobalScopes()
            ->where('iam_user_id', $new->id)
            ->where('iam_account_id', $account->id)
            ->where('iam_role_id', $role->id)
            ->delete();

        \NextDeveloper\IAM\Services\RolesService::assignOwnerRoles($new, $account->fresh());

        return true;
    }

    /**
     * True if the user is the owner or an active member of the account.
     */
    public static function isMemberOf(Users $user, Accounts $account) : bool
    {
        return $account->iam_user_id == $user->id
            || AccountUsers::withoutGlobalScopes()
                ->where('iam_account_id', $account->id)
                ->where('iam_user_id', $user->id)
                ->exists();
    }
}
