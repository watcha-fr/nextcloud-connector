<?php

declare(strict_types=1);

namespace OCA\Watcha\Tests\Unit\Listener;

use OCA\Watcha\BackgroundJob\RegisterUserJob;
use OCA\Watcha\Listener\UserCreatedListener;
use OCA\Watcha\Service\SynapseRegistrar;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\User\Backend\IGetDisplayNameBackend;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserCreatedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UserCreatedListenerTest extends TestCase {

    private const SERVICE_ACCOUNT = "watcha";

    private $jobList;
    private $groupManager;
    private $userManager;
    private $userSession;
    private $registrar;
    private UserCreatedListener $listener;

    protected function setUp(): void {
        parent::setUp();

        $this->jobList = $this->createMock(IJobList::class);
        $this->groupManager = $this->createMock(IGroupManager::class);
        $this->userManager = $this->createMock(IUserManager::class);
        $this->userSession = $this->createMock(IUserSession::class);
        $this->registrar = $this->createMock(SynapseRegistrar::class);
        $this->registrar->method("getServiceAccount")
            ->willReturn(self::SERVICE_ACCOUNT);

        $this->listener = new UserCreatedListener(
            $this->jobList,
            $this->groupManager,
            $this->userManager,
            $this->userSession,
            $this->registrar,
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * Bouchonner les deux questions, toujours. Un mock dont `isAdmin()` n'est
     * pas configuré renvoie `null` là où le code attend un `bool` : la
     * TypeError qui s'ensuit est rattrapée par le `catch (\Throwable)` du
     * listener, et le test part alors dans la branche de repli en file sans
     * rien dire de la vraie cause.
     */
    private function inPartnerGroup(bool $yes): void {
        $this->groupManager->method("isInGroup")->willReturn($yes);
        $this->groupManager->method("isAdmin")->willReturn(false);
    }

    private function asAdmin(): void {
        $this->groupManager->method("isInGroup")->willReturn(false);
        $this->groupManager->method("isAdmin")->willReturn(true);
    }

    private function user(string $uid = "jdupont", ?string $email = "jdupont@example.org"): IUser {
        $user = $this->createMock(IUser::class);
        $user->method("getUID")->willReturn($uid);
        $user->method("getSystemEMailAddress")->willReturn($email);
        $user->method("getEMailAddress")->willReturn($email);
        $user->method("getDisplayName")->willReturn("Jean Dupont");
        return $user;
    }

    /** L'événement de création ne porte que l'identifiant : on relit le compte. */
    private function creation(IUser $user): UserCreatedEvent {
        $this->userManager->method("get")->willReturn($user);
        return new UserCreatedEvent($user, "");
    }

    private function actingAs(?string $uid): void {
        if ($uid === null) {
            $this->userSession->method("getUser")->willReturn(null);
            return;
        }
        $actor = $this->createMock(IUser::class);
        $actor->method("getUID")->willReturn($uid);
        $this->userSession->method("getUser")->willReturn($actor);
    }

    /**
     * Le cas courant : le compte naît avec son adresse, il part tout de suite.
     * Rien en file — c'est tout l'objet du changement.
     */
    public function testACompleteAccountIsDeclaredAtOnce(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs("admin");
        $this->inPartnerGroup(false);

        $this->registrar->expects($this->once())
            ->method("registerUser")
            ->with("jdupont", "jdupont@example.org", "Jean Dupont", false, false);
        $this->registrar->expects($this->once())->method("markDeclared")->with("jdupont");
        $this->jobList->expects($this->never())->method("add");

        $this->listener->handle($this->creation($this->user()));
    }

    /**
     * Le groupe Nextcloud dit le statut : créé dans `partner`, le compte doit
     * être partenaire dans Matrix aussi.
     */
    public function testAnAccountInThePartnerGroupIsDeclaredAsAPartner(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs("admin");
        $this->inPartnerGroup(true);

        $this->registrar->expects($this->once())
            ->method("registerUser")
            ->with("jdupont", "jdupont@example.org", "Jean Dupont", true, false);

        $this->listener->handle($this->creation($this->user()));
    }

    /**
     * Un compte créé administrateur ici doit l'être dans les trois systèmes.
     * Sans cela il n'était administrateur que de son espace documentaire, et
     * membre ordinaire dans la messagerie et dans l'annuaire.
     */
    public function testAnAdminAccountIsDeclaredAsAnAdmin(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs("admin");
        $this->asAdmin();

        $this->registrar->expects($this->once())
            ->method("registerUser")
            ->with("jdupont", "jdupont@example.org", "Jean Dupont", false, true);

        $this->listener->handle($this->creation($this->user()));
    }

    /**
     * Nextcloud crée le compte d'abord et pose l'adresse ensuite. Sans elle il
     * n'y a rien à déclarer, et rien à mettre en file non plus : c'est
     * l'arrivée de l'adresse qui nous rappellera.
     */
    public function testAnAccountWithoutAnAddressWaits(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs("admin");

        $this->registrar->expects($this->never())->method("registerUser");
        $this->jobList->expects($this->never())->method("add");

        $this->listener->handle($this->creation($this->user("jdupont", null)));
    }

    /** L'adresse arrive : le compte devient déclarable, il part aussitôt. */
    public function testTheArrivingAddressDeclaresTheAccount(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs("admin");

        $this->inPartnerGroup(false);

        $this->registrar->expects($this->once())
            ->method("registerUser")
            ->with("jdupont", "jdupont@example.org", "Jean Dupont", false, false);

        $this->listener->handle(
            new UserChangedEvent($this->user(), "eMailAddress", "jdupont@example.org", "")
        );
    }

    /**
     * Première connexion par user_oidc : l'objet compte a gardé l'identifiant
     * comme nom, le backend a déjà le vrai. C'est le vrai qui doit partir,
     * sans quoi la personne s'affiche par son UUID dans la messagerie.
     */
    public function testTheBackendNameIsSentWhenTheAccountNameIsStale(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs(null);
        $this->inPartnerGroup(true);

        $uid = "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d";
        $this->registrar->expects($this->once())
            ->method("registerUser")
            ->with($uid, "jmartin@example.org", "Jeanne Martin", true, false);

        $this->listener->handle(new UserChangedEvent(
            $this->oidcUser($uid, "Jeanne Martin"),
            "eMailAddress",
            "jmartin@example.org",
            ""
        ));
    }

    /** Aucun nom connu : rien n'est envoyé, Synapse affichera l'adresse. */
    public function testNoNameIsSentWhenOnlyTheIdentifierIsKnown(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs(null);
        $this->inPartnerGroup(true);

        $uid = "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d";
        $this->registrar->expects($this->once())
            ->method("registerUser")
            ->with($uid, "jmartin@example.org", null, true, false);

        $this->listener->handle(new UserChangedEvent(
            $this->oidcUser($uid, $uid),
            "eMailAddress",
            "jmartin@example.org",
            ""
        ));
    }

    /** Un compte user_oidc : nom périmé dans l'objet, `$backendName` en base. */
    private function oidcUser(string $uid, string $backendName): IUser {
        $backend = $this->createMock(IGetDisplayNameBackend::class);
        $backend->method("getDisplayName")->willReturn($backendName);

        $user = $this->createMock(IUser::class);
        $user->method("getUID")->willReturn($uid);
        $user->method("getSystemEMailAddress")->willReturn("jmartin@example.org");
        $user->method("getEMailAddress")->willReturn("jmartin@example.org");
        $user->method("getDisplayName")->willReturn($uid);
        $user->method("getBackend")->willReturn($backend);
        return $user;
    }

    /** Un compte déjà déclaré ne repart pas si son adresse change plus tard. */
    public function testAnAlreadyDeclaredAccountIsNotDeclaredTwice(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->registrar->method("isDeclared")->willReturn(true);
        $this->actingAs("admin");

        $this->registrar->expects($this->never())->method("registerUser");
        $this->jobList->expects($this->never())->method("add");

        $this->listener->handle(
            new UserChangedEvent($this->user(), "eMailAddress", "autre@example.org", "jdupont@example.org")
        );
    }

    /** Les autres champs ne nous concernent pas. */
    public function testAnotherChangedFeatureIsIgnored(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs("admin");

        $this->registrar->expects($this->never())->method("registerUser");

        $this->listener->handle(
            new UserChangedEvent($this->user(), "quota", "5 GB", "1 GB")
        );
    }

    /**
     * Le geste doit survivre à une panne de Synapse : la file reprend le relais
     * plutôt que de perdre le compte.
     */
    public function testAnUnreachableSynapseFallsBackToTheQueue(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs("admin");
        $this->inPartnerGroup(false);
        $this->registrar->method("registerUser")
            ->willThrowException(new \RuntimeException("connexion refusée"));

        $this->registrar->expects($this->never())->method("markDeclared");
        $this->jobList->expects($this->once())
            ->method("add")
            ->with(RegisterUserJob::class, ["uid" => "jdupont"]);

        $this->listener->handle($this->creation($this->user()));
    }

    /**
     * Sans cette garde, l'écriture que Synapse fait dans Nextcloud réveillerait
     * le listener qui vient de l'appeler : boucle, second courriel de
     * bienvenue et ligne d'audit en double.
     */
    public function testAnAccountCreatedByWatchaItselfIsIgnored(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs(self::SERVICE_ACCOUNT);

        $this->registrar->expects($this->never())->method("registerUser");
        $this->jobList->expects($this->never())->method("add");

        $this->listener->handle($this->creation($this->user()));
    }

    /**
     * `occ` n'ouvre pas de session : c'est un compte créé par un
     * administrateur, il doit remonter.
     */
    public function testAnAccountCreatedWithoutASessionIsDeclared(): void {
        $this->registrar->method("isConfigured")->willReturn(true);
        $this->actingAs(null);
        $this->inPartnerGroup(false);

        $this->registrar->expects($this->once())->method("registerUser");

        $this->listener->handle($this->creation($this->user()));
    }

    /**
     * Le connecteur est installé chez des clients dont Synapse n'est pas le
     * maître d'identité : sans configuration, il ne se passe rien.
     */
    public function testNothingHappensWithoutConfiguration(): void {
        $this->registrar->method("isConfigured")->willReturn(false);

        $this->registrar->expects($this->never())->method("registerUser");
        $this->jobList->expects($this->never())->method("add");

        $this->listener->handle($this->creation($this->user()));
    }

    public function testAnUnrelatedEventIsIgnored(): void {
        $this->registrar->method("isConfigured")->willReturn(true);

        $this->registrar->expects($this->never())->method("registerUser");
        $this->jobList->expects($this->never())->method("add");

        $this->listener->handle(new Event());
    }
}
