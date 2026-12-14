<?php

declare(strict_types=1);

namespace OCA\Watcha\Tests\Unit\Service;

use OCA\Watcha\Service\DisplayName;
use OCP\IUser;
use OCP\User\Backend\IGetDisplayNameBackend;
use PHPUnit\Framework\TestCase;

class DisplayNameTest extends TestCase {

    private const UID = "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d";

    private function backend(string $name) {
        $backend = $this->createMock(IGetDisplayNameBackend::class);
        $backend->method("getDisplayName")->willReturn($name);
        return $backend;
    }

    private function user(string $cached, $backend = null): IUser {
        $user = $this->createMock(IUser::class);
        $user->method("getUID")->willReturn(self::UID);
        $user->method("getDisplayName")->willReturn($cached);
        $user->method("getBackend")->willReturn($backend);
        return $user;
    }

    /**
     * Le cas observé : user_oidc a enregistré le nom, mais l'objet compte
     * a gardé l'identifiant lu avant. Le backend fait foi.
     */
    public function testTheBackendWinsOverAStaleCachedName(): void {
        $user = $this->user(self::UID, $this->backend("Jeanne Martin"));

        $this->assertSame("Jeanne Martin", DisplayName::of($user));
    }

    /** Sans nom nulle part, on n'envoie rien : Synapse affichera l'adresse. */
    public function testANameEqualToTheIdentifierIsNoName(): void {
        $user = $this->user(self::UID, $this->backend(self::UID));

        $this->assertNull(DisplayName::of($user));
    }

    public function testAnEmptyNameIsNoName(): void {
        $user = $this->user("", $this->backend("  "));

        $this->assertNull(DisplayName::of($user));
    }

    /** Un backend qui ne sait pas donner de nom : on garde celui du compte. */
    public function testWithoutABackendNameTheAccountNameIsKept(): void {
        $this->assertSame("Jean Dupont", DisplayName::of($this->user("Jean Dupont")));
    }

    /** Le backend n'a pas encore de nom, le compte en a un : on le garde. */
    public function testAnAccountNameIsKeptWhenTheBackendHasNone(): void {
        $user = $this->user("Jean Dupont", $this->backend(self::UID));

        $this->assertSame("Jean Dupont", DisplayName::of($user));
    }

    public function testTheNameIsTrimmed(): void {
        $user = $this->user(self::UID, $this->backend("  Jeanne Martin "));

        $this->assertSame("Jeanne Martin", DisplayName::of($user));
    }
}
