<?php

declare(strict_types=1);

namespace BroChat\Tests\Integration;

final class AccountsTest extends AppTestCase
{
    public function testLoginAndLogout(): void
    {
        $this->createAuthor('mike');

        $bad = $this->post('/login', ['username' => 'mike', 'password' => 'wrong password']);
        self::assertSame(401, $bad->status);
        self::assertStringContainsString('Wrong username or password', $bad->body);

        $good = $this->post('/login', ['username' => 'MIKE', 'password' => 'correct horse', 'next' => '/write']);
        self::assertRedirect($good, '/write');
        self::assertStringContainsString('Log out', $this->get('/')->body);

        self::assertRedirect($this->post('/logout'), '/');
        self::assertStringContainsString('href="/login"', $this->get('/')->body);
    }

    public function testLoginDoesNotRedirectOffSite(): void
    {
        $this->createAuthor('mike');

        foreach (['https://evil.example', '//evil.example', '/\\evil.example', "/\t/evil.example", "/\n/evil.example", '/ /evil.example'] as $next) {
            $response = $this->post('/login', ['username' => 'mike', 'password' => 'correct horse', 'next' => $next]);
            self::assertRedirect($response, '/');
            $this->logout();
        }
    }

    public function testRepeatedFailuresAreThrottled(): void
    {
        $this->createAuthor('mike');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['username' => 'mike', 'password' => 'guess ' . $i]);
        }

        $response = $this->post('/login', ['username' => 'mike', 'password' => 'correct horse']);

        self::assertSame(429, $response->status);
    }

    public function testInviteAFriend(): void
    {
        $this->loginAs($this->createAuthor('mike'));

        self::assertRedirect($this->post('/authors/invite', ['note' => 'Dave']), '/authors');
        $page = $this->get('/authors')->body;
        self::assertStringContainsString('https://bro.example/join/', $page);
        $joinPath = self::findLink('#/join/[0-9a-f]{48}#', $page);
        self::assertStringNotContainsString($joinPath, $this->get('/authors')->body, 'The link is shown only once');
        self::assertStringContainsString('Dave', $this->get('/authors')->body);

        $this->logout();
        $form = $this->get($joinPath);
        self::assertSame(200, $form->status);
        self::assertStringContainsString('mike invited you', $form->body);

        $invalid = $this->post($joinPath, [
            'username' => 'Mike', 'display_name' => 'Dave', 'password' => 'short', 'password_confirm' => 'short',
        ]);
        self::assertSame(422, $invalid->status);
        self::assertStringContainsString('That username is taken', $invalid->body);
        self::assertStringContainsString('at least 10 characters', $invalid->body);

        $joined = $this->post($joinPath, [
            'username' => 'dave', 'display_name' => 'Dave', 'password' => 'long enough pw', 'password_confirm' => 'long enough pw',
        ]);
        self::assertRedirect($joined, '/write');
        self::assertSame(200, $this->get('/write')->status, 'New author is logged in');

        $this->logout();
        self::assertSame(404, $this->get($joinPath)->status, 'Invites work once');
        self::assertSame('mike', $this->app->users->find((int) $this->app->users->findByUsername('dave')?->invitedBy)?->username);
    }

    public function testRevokeInvite(): void
    {
        $mike = $this->createAuthor('mike');
        $token = $this->app->tokens->createInvite($mike->id, 'oops');
        $this->loginAs($mike);
        $invite = $this->app->tokens->pendingInvites()[0];

        $this->post("/invites/{$invite->id}/revoke");

        self::assertSame(404, $this->get("/join/{$token}")->status);
    }

    public function testDeactivateAndReactivateAnAuthor(): void
    {
        $mike = $this->createAuthor('mike');
        $dave = $this->createAuthor('dave');

        // Dave is logged in on his own phone…
        $this->loginAs($dave);
        $davesSession = $this->session;

        // …while Mike switches his account off from another device.
        $this->session = new \BroChat\Auth\Session();
        $this->loginAs($mike);
        self::assertRedirect($this->post('/authors/dave/deactivate'), '/authors');
        self::assertSame(400, $this->post('/authors/mike/deactivate')->status, 'Cannot switch yourself off');

        $mikesSession = $this->session;
        $this->session = $davesSession;
        self::assertRedirect($this->get('/write'), '/login?next=%2Fwrite');
        self::assertSame(401, $this->post('/login', ['username' => 'dave', 'password' => 'correct horse'])->status);

        $this->session = $mikesSession;
        $this->post('/authors/dave/activate');
        $this->session = $davesSession;
        $this->loginAs($dave);
    }

    public function testPasswordResetLink(): void
    {
        $this->createAuthor('dave');
        $this->loginAs($this->createAuthor('mike'));

        $this->post('/authors/dave/reset-link');
        $resetPath = self::findLink('#/reset/[0-9a-f]{48}#', $this->get('/authors')->body);
        $this->logout();

        self::assertStringContainsString('dave', $this->get($resetPath)->body);
        $mismatch = $this->post($resetPath, ['password' => 'new password 1', 'password_confirm' => 'new password 2']);
        self::assertSame(422, $mismatch->status);

        self::assertRedirect($this->post($resetPath, ['password' => 'new password 1', 'password_confirm' => 'new password 1']), '/');
        $this->logout();
        self::assertSame(404, $this->get($resetPath)->status, 'Reset links work once');
        self::assertRedirect($this->post('/login', ['username' => 'dave', 'password' => 'new password 1']), '/');
    }

    public function testChangeOwnPasswordAndProfile(): void
    {
        $this->loginAs($this->createAuthor('mike'));

        $wrong = $this->post('/account/password', [
            'current_password' => 'nope', 'password' => 'brand new pass', 'password_confirm' => 'brand new pass',
        ]);
        self::assertSame(422, $wrong->status);
        self::assertStringContainsString('current password was wrong', $wrong->body);

        self::assertRedirect($this->post('/account/password', [
            'current_password' => 'correct horse', 'password' => 'brand new pass', 'password_confirm' => 'brand new pass',
        ]), '/account');

        self::assertRedirect($this->post('/account', ['display_name' => 'Mighty Mike', 'bio' => 'I <3 punk']), '/account');
        $authorPage = $this->get('/author/mike')->body;
        self::assertStringContainsString('Mighty Mike', $authorPage);
        self::assertStringContainsString('I &lt;3 punk', $authorPage);

        $this->logout();
        $this->loginAs($this->app->users->findByUsername('mike') ?? self::fail(), 'brand new pass');
    }

    public function testAuthorPagesRequireLogin(): void
    {
        $this->createAuthor('dave');

        self::assertRedirect($this->get('/authors'), '/login?next=%2Fauthors');
        self::assertSame(401, $this->post('/authors/invite')->status);
        self::assertSame(401, $this->post('/authors/dave/deactivate')->status);
        self::assertSame(401, $this->post('/authors/dave/reset-link')->status);
    }

    private static function findLink(string $pattern, string $html): string
    {
        self::assertSame(1, preg_match($pattern, $html, $matches), "No link matching {$pattern}");

        return $matches[0];
    }

    public function testPasswordResetLogsOutOtherSessions(): void
    {
        $dave = $this->createAuthor('dave');
        $this->loginAs($dave);
        $stolenSession = $this->session;

        $this->session = new \BroChat\Auth\Session();
        $token = $this->app->tokens->createPasswordReset($dave->id, null);
        $this->post("/reset/{$token}", ['password' => 'new password 1', 'password_confirm' => 'new password 1']);
        self::assertSame(200, $this->get('/write')->status, 'The person who reset is logged in');

        $this->session = $stolenSession;
        self::assertRedirect($this->get('/write'), '/login?next=%2Fwrite');
    }

    public function testChangingPasswordLogsOutOtherSessionsButNotThisOne(): void
    {
        $mike = $this->createAuthor('mike');
        $this->loginAs($mike);
        $otherSession = $this->session;

        $this->session = new \BroChat\Auth\Session();
        $this->loginAs($mike);
        $this->post('/account/password', [
            'current_password' => 'correct horse', 'password' => 'brand new pass', 'password_confirm' => 'brand new pass',
        ]);
        self::assertSame(200, $this->get('/write')->status);

        $this->session = $otherSession;
        self::assertRedirect($this->get('/write'), '/login?next=%2Fwrite');
    }

    public function testInviteCanOnlyBeClaimedOnce(): void
    {
        $token = $this->app->tokens->createInvite(null);
        $invite = $this->app->tokens->findValidInvite($token) ?? self::fail();

        // Two requests that both looked the invite up before either used it.
        self::assertTrue($this->app->tokens->claimInvite($invite->id));
        self::assertFalse($this->app->tokens->claimInvite($invite->id));
    }

    public function testPasswordResetCanOnlyBeConsumedOnce(): void
    {
        $dave = $this->createAuthor('dave');
        $token = $this->app->tokens->createPasswordReset($dave->id, null);
        $reset = $this->app->tokens->findValidPasswordReset($token) ?? self::fail();

        self::assertTrue($this->app->tokens->consumePasswordReset($reset['id']));
        self::assertFalse($this->app->tokens->consumePasswordReset($reset['id']));
    }

    public function testPasswordsLongerThanBcryptAcceptsAreRejected(): void
    {
        self::assertSame([], \BroChat\Repository\UserRepository::validatePassword(str_repeat('a', 72), str_repeat('a', 72)));
        self::assertNotSame([], \BroChat\Repository\UserRepository::validatePassword(str_repeat('a', 73), str_repeat('a', 73)));
        // Multi-byte characters count by bytes: 25 × 3 bytes = 75.
        self::assertNotSame([], \BroChat\Repository\UserRepository::validatePassword(str_repeat('€', 25), str_repeat('€', 25)));
    }

    public function testChangingPasswordCancelsOutstandingResetLinks(): void
    {
        $mike = $this->createAuthor('mike');
        $token = $this->app->tokens->createPasswordReset($mike->id, null);
        $this->loginAs($mike);

        $this->post('/account/password', [
            'current_password' => 'correct horse', 'password' => 'brand new pass', 'password_confirm' => 'brand new pass',
        ]);

        $this->logout();
        self::assertSame(404, $this->get("/reset/{$token}")->status);
    }

    public function testSwitchingAnAccountOffAndOnEndsItsOldSessions(): void
    {
        $dave = $this->createAuthor('dave');
        $this->loginAs($dave);
        $davesOldSession = $this->session;

        // Dave's session makes no request while the account is off.
        $this->app->users->setActive($dave->id, false);
        $this->app->users->setActive($dave->id, true);

        $this->session = $davesOldSession;
        self::assertRedirect($this->get('/write'), '/login?next=%2Fwrite');
    }

    public function testPasswordChangeFailsIfCredentialsChangedSinceTheSessionStarted(): void
    {
        $mike = $this->createAuthor('mike');

        // A request validated under epoch 0, racing a reset that already moved the account on.
        self::assertTrue($this->app->users->setPassword($mike->id, 'reset password', null));
        self::assertFalse($this->app->users->setPassword($mike->id, 'attacker password', expectedEpoch: 0));

        self::assertNotNull($this->app->users->verifyCredentials('mike', 'reset password'));
    }
}
