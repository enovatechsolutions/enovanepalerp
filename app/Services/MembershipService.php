<?php

namespace App\Services;

use App\Mail\CompanyInvitationMail;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Support\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\NewAccessToken;
use SensitiveParameter;
use Throwable;

/**
 * The only code that gives people access to a company, changes their place in it, or lets an
 * administrator change a login. One login can belong to several companies, so an administrator
 * must never gain anything in another company through it, and never learns which one it is.
 *
 * Locks are always taken in this order: the person, the members of the company, the invitation.
 */
class MembershipService
{
    private const INVITATION_DAYS = 7;

    /** Two requests that wait for each other are ended by the database. The ended one runs again. */
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CompanyContext $context,
        private readonly AuditLogger $auditLogger,
        private readonly PasswordCheck $passwordCheck,
        private readonly CompanySender $sender,
    ) {}

    /**
     * Creates a login for an address that has none yet and adds it to the company.
     *
     * @param  array{name: string, email: string, password: string, phone?: ?string, designation?: ?string}  $data
     * @param  array<int, int>  $roleIds
     *
     * @throws UniqueConstraintViolationException when the address already has a login
     */
    public function createLogin(Company $company, #[SensitiveParameter] array $data, array $roleIds): User
    {
        $passwordHash = Hash::make($data['password']);

        return $this->context->run($company, fn (): User => DB::transaction(function () use ($company, $data, $roleIds, $passwordHash): User {
            $person = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $passwordHash,
                'is_active' => true,
            ]);

            $this->addMember($person, $company, $roleIds, $data['designation'] ?? null, $data['phone'] ?? null);
            $this->auditLogger->log('user.created', $person, null, ['email' => $person->email, 'role_ids' => $roleIds]);

            return $person;
        }));
    }

    /**
     * Asks a person with a login to join. Inviting again replaces the earlier link. Nothing is sent here.
     *
     * The administrator of another company may change the address of the person at this very moment.
     * The link must not follow that change, because only the address that was asked for is trusted.
     *
     * @param  array<int, int>  $roleIds
     * @param  User|null  $invitedBy  null when the server operator invites
     * @return array{invitation: CompanyInvitation, token: string, url: string}
     */
    public function invite(Company $company, User $person, array $roleIds, ?string $designation, ?string $phone, ?User $invitedBy): array
    {
        $token = Str::random(40);

        $invitation = $this->context->run($company, fn (): CompanyInvitation => DB::transaction(function () use ($company, $person, $roleIds, $designation, $phone, $invitedBy, $token): CompanyInvitation {
            $requestedEmail = $person->email;
            $person = $person->lockedCopy();

            if ($person->email !== $requestedEmail) {
                throw ValidationException::withMessages(['email' => 'This email cannot be used.']);
            }

            if ($person->memberships()->where('company_id', $company->id)->exists()) {
                throw ValidationException::withMessages(['email' => 'This person is already in your list.']);
            }

            $invitation = CompanyInvitation::updateOrCreate(
                ['company_id' => $company->id, 'user_id' => $person->id],
                [
                    'email' => $person->email,
                    'role_ids' => array_values(array_unique(array_map(intval(...), $roleIds))),
                    'designation' => $designation,
                    'phone' => $phone,
                    'token_hash' => CompanyInvitation::hashToken($token),
                    'invited_by' => $invitedBy?->id,
                    'expires_at' => now()->addDays(self::INVITATION_DAYS),
                    'accepted_at' => null,
                    'revoked_at' => null,
                ],
            );

            $this->auditLogger->log('company_invitation.created', $invitation, null, $invitation->only(['email', 'role_ids']), $invitedBy?->id);

            return $invitation;
        }, self::ATTEMPTS));

        return [
            'invitation' => $invitation,
            'token' => $token,
            'url' => rtrim((string) config('app.url'), '/').'/invitation/'.$token,
        ];
    }

    /**
     * False when no message left the server, so the link must be passed on by hand.
     */
    public function emailInvitation(CompanyInvitation $invitation, string $url): bool
    {
        if (config('mail.default') === 'log') {
            return false;
        }

        try {
            Mail::to($invitation->email)->send(new CompanyInvitationMail([
                ...$this->context->run($invitation->company, $this->sender->details(...)),
                'email' => $invitation->email,
                'designation' => $invitation->designation,
                'invitation_url' => $url,
                'expires_at' => $invitation->expires_at->format('Y-m-d H:i'),
            ]));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    public function cancelInvitation(CompanyInvitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $wasOpen = CompanyInvitation::whereKey($invitation->id)->open()->update(['revoked_at' => now()]);

            if ($wasOpen === 0) {
                throw ValidationException::withMessages(['invitation' => 'This invitation is no longer open.']);
            }

            $this->auditLogger->log('company_invitation.cancelled', $invitation, null, ['email' => $invitation->email]);
        }, self::ATTEMPTS);
    }

    /**
     * @return 'open'|'expired'|'used'|'cancelled'
     */
    public function invitationStatus(CompanyInvitation $invitation): string
    {
        return match (true) {
            $invitation->accepted_at !== null => 'used',
            $invitation->revoked_at !== null, ! $this->isStillWanted($invitation) => 'cancelled',
            $invitation->expires_at->isPast() => 'expired',
            default => 'open',
        };
    }

    /**
     * @return array{person: User, company: Company, token: NewAccessToken}
     */
    public function acceptInvitation(CompanyInvitation $invitation, #[SensitiveParameter] string $password, #[SensitiveParameter] string $newPassword): array
    {
        $this->refuseUnlessOpen($invitation);

        $person = $this->passwordCheck->verify($invitation->email, $password, 'The password is not correct.');
        $newPasswordHash = $this->passwordCheck->hashOfDifferent($newPassword, $person);

        $accepted = DB::transaction(function () use ($invitation, $person, $newPasswordHash): array {
            $person = $this->passwordCheck->lock($person, 'The password is not correct.');
            $this->lockMembers($invitation->company);

            // Inviting again keeps the record but changes its token and perhaps its roles.
            $invitation = CompanyInvitation::where('token_hash', $invitation->token_hash)->lockForUpdate()->first();
            $this->refuseUnlessOpen($invitation);

            $token = $this->joinWithNewPassword($person, $invitation->company, $invitation->role_ids, $newPasswordHash, $invitation->designation, $invitation->phone);
            $invitation->update(['accepted_at' => now()]);

            $this->context->run($invitation->company, fn () => $this->auditLogger->log('company_invitation.accepted', $invitation, null, $invitation->only(['email', 'role_ids']), $person->id));

            return ['person' => $person, 'company' => $invitation->company, 'token' => $token];
        }, self::ATTEMPTS);

        $this->auditLogger->logForPerson('auth.password_changed', $accepted['person'], ['email' => $accepted['person']->email], $accepted['person']->id);

        return $accepted;
    }

    /**
     * The only way an existing login gets into a further company. The administrator who created the
     * login may know its password or be signed in with it, so the person must choose a new one and
     * every session ends. Call it in a transaction that began with PasswordCheck::lock().
     *
     * @param  array<int, int>  $roleIds
     */
    public function joinWithNewPassword(User $person, Company $company, array $roleIds, string $newPasswordHash, ?string $designation = null, ?string $phone = null): NewAccessToken
    {
        $person->update(['password' => $newPasswordHash]);
        $person->revokeTokens();
        $this->addMember($person, $company, $roleIds, $designation, $phone);

        return $person->createToken('web-spa');
    }

    /**
     * Phone, designation, access and roles belong to the company. Name, email and password belong to
     * the login, and an administrator may change them only while no other company knows the person.
     *
     * @param  array{name?: string, email?: string, password?: ?string, phone?: ?string, designation?: ?string, is_active?: bool, role_ids?: array<int, int>}  $changes
     * @param  HasAbilities|null  $currentToken  stays valid when administrators change their own password
     */
    public function update(Company $company, User $person, #[SensitiveParameter] array $changes, ?HasAbilities $currentToken): CompanyMembership
    {
        $loginChanges = array_filter(Arr::only($changes, ['name', 'email', 'password']), fn (?string $value): bool => $value !== null);

        if (isset($loginChanges['password'])) {
            $loginChanges['password'] = Hash::make($loginChanges['password']);
        }

        return $this->context->run($company, fn (): CompanyMembership => DB::transaction(function () use ($company, $person, $changes, $loginChanges, $currentToken): CompanyMembership {
            $person = $person->lockedCopy();
            $membership = $this->lockMembers($company)->firstWhere('user_id', $person->id);

            if ($loginChanges !== [] && ! $this->canManageLogin($company, $person)) {
                throw ValidationException::withMessages([
                    array_key_first($loginChanges) => 'This person manages their own login. Ask them to change it, or ask the server operator to reset it.',
                ]);
            }

            $loginFields = isset($loginChanges['email']) ? ['name', 'email'] : ['name'];
            $old = $this->auditedValues($person, $membership, $loginFields);
            $this->updateLogin($person, $loginChanges);
            $membership->update(Arr::only($changes, ['phone', 'designation', 'is_active']));

            if (isset($changes['role_ids'])) {
                $person->roles()->sync($changes['role_ids']);
            }

            if (! $this->administrators($company)->exists()) {
                throw ValidationException::withMessages([
                    isset($changes['role_ids']) ? 'role_ids' : 'is_active' => 'A company needs at least one active administrator.',
                ]);
            }

            $this->cancelInvitationsUnlessAdministrator($company, $person);

            if (! $person->canSignIn()) {
                $person->revokeTokens();
            } elseif (isset($loginChanges['password'])) {
                $person->revokeTokens(except: $currentToken);
            }

            $new = $this->auditedValues($person, $membership, $loginFields);
            $this->auditLogger->log('user.updated', $person, $old, isset($loginChanges['password']) ? [...$new, 'password_reset' => true] : $new);

            return $membership;
        }, self::ATTEMPTS));
    }

    /**
     * People who may do everything in the company, and who hear from the operator of the server.
     *
     * @return Collection<int, User>
     */
    public function holdersOfTheAdminRole(Company $company): Collection
    {
        return $this->context->run($company, fn (): Collection => User::query()
            ->where('is_active', true)
            ->whereHas('memberships', fn (Builder $query) => $query->where('company_id', $company->id)->where('is_active', true))
            ->whereHas('roles', fn (Builder $query) => $query->where('slug', 'admin'))
            ->orderBy('id')
            ->get());
    }

    /**
     * Former companies count too: a person who left one can be let in again there, and would then
     * enter it with a password that this administrator chose. The same would open all companies
     * of a cloud server with the login of its operator.
     */
    public function canManageLogin(Company $company, User $person): bool
    {
        return ! $person->is_operator
            && ! $person->memberships()->where('company_id', '!=', $company->id)->exists();
    }

    /**
     * @param  array<int, int>  $roleIds
     */
    private function addMember(User $person, Company $company, array $roleIds, ?string $designation, ?string $phone): void
    {
        $company->memberships()->create([
            'user_id' => $person->id,
            'designation' => $designation,
            'phone' => $phone,
        ]);

        $this->context->run($company, fn () => $person->roles()->sync($roleIds));
    }

    /**
     * @param  array{name?: string, email?: string, password?: string}  $changes
     */
    private function updateLogin(User $person, array $changes): void
    {
        try {
            $person->update($changes);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'This email cannot be used.']);
        }
    }

    /**
     * Without this lock two administrators who leave at the same moment would each still count the other.
     *
     * @return Collection<int, CompanyMembership>
     */
    private function lockMembers(Company $company): Collection
    {
        return $company->memberships()->lockForUpdate()->get();
    }

    /**
     * People who can manage the members of the selected company now.
     *
     * @return Builder<User>
     */
    private function administrators(Company $company): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('memberships', fn (Builder $query) => $query->where('company_id', $company->id)->where('is_active', true))
            ->whereHas('roles', fn (Builder $query) => $query
                ->where('slug', 'admin')
                ->orWhereHas('permissions', fn (Builder $query) => $query->where('slug', 'users.manage')));
    }

    /**
     * Somebody who may no longer manage people must not get a second login in through an old link.
     */
    private function cancelInvitationsUnlessAdministrator(Company $company, User $person): void
    {
        if ($this->administrators($company)->whereKey($person->id)->exists()) {
            return;
        }

        $company->invitations()->open()
            ->where(fn (Builder $query) => $query->where('invited_by', $person->id)->orWhere('user_id', $person->id))
            ->update(['revoked_at' => now()]);
    }

    private function refuseUnlessOpen(?CompanyInvitation $invitation): void
    {
        $status = $invitation ? $this->invitationStatus($invitation) : 'cancelled';

        if ($status !== 'open') {
            throw ValidationException::withMessages(['invitation' => match ($status) {
                'used' => 'This invitation was already used. Sign in instead.',
                'expired' => 'This invitation has expired. Ask for a new one.',
                default => 'This invitation is no longer valid. Ask for a new one.',
            }]);
        }
    }

    private function isStillWanted(CompanyInvitation $invitation): bool
    {
        $company = $invitation->company()->first();
        $person = $invitation->user()->first();

        if (! $company->is_active || $person->email !== $invitation->email || $person->memberships()->where('company_id', $company->id)->exists()) {
            return false;
        }

        return $invitation->invited_by === null
            || $this->context->run($company, fn (): bool => $this->administrators($company)->whereKey($invitation->invited_by)->exists());
    }

    /**
     * @param  list<string>  $loginFields
     * @return array<string, mixed>
     */
    private function auditedValues(User $person, CompanyMembership $membership, array $loginFields): array
    {
        return [
            ...$person->only($loginFields),
            ...$membership->only(['phone', 'designation', 'is_active']),
            'role_ids' => $person->roles()->pluck('roles.id')->all(),
        ];
    }
}
