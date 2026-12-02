<?php

declare(strict_types=1);

namespace OCA\Watcha\Tests\Unit\Service;

use OCA\Watcha\Service\GroupShareLocator;
use OCA\Watcha\Service\RoomFolderResolver;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The folder must be resolved by file id, never by name: a mount name is
 * per-recipient, so the same folder is `/Nouveau dossier` for its owner and
 * `/FACILITATEURS` for a member who renamed it.
 */
class RoomFolderResolverTest extends TestCase {

    private const GROUP_ID = "c4d96a06b7_!room:example.org";

    private IShareManager&MockObject $shareManager;
    private IGroupManager&MockObject $groupManager;
    private IUserManager&MockObject $userManager;
    private GroupShareLocator&MockObject $locator;
    private IAppConfig&MockObject $appConfig;
    private IRootFolder&MockObject $rootFolder;
    private RoomFolderResolver $resolver;

    protected function setUp(): void {
        parent::setUp();

        $this->shareManager = $this->createMock(IShareManager::class);
        $this->groupManager = $this->createMock(IGroupManager::class);
        $this->userManager = $this->createMock(IUserManager::class);
        $this->locator = $this->createMock(GroupShareLocator::class);
        $this->appConfig = $this->createMock(IAppConfig::class);

        // By default the share target leads to the shared folder, as it does for
        // any recipient: their mount *is* the folder.
        $userFolder = $this->createMock(Folder::class);
        $userFolder->method("get")->willReturn($this->node(59, "/alice/files/mount"));
        $this->rootFolder = $this->rootFolderWith($userFolder);

        $this->userManager->method("get")->willReturn($this->createMock(IUser::class));
        $this->groupManager->method("get")->willReturn($this->groupContaining(true));

        $this->resolver = new RoomFolderResolver(
            $this->shareManager,
            $this->groupManager,
            $this->userManager,
            $this->locator,
            $this->appConfig,
            $this->createMock(LoggerInterface::class),
            $this->rootFolder,
        );
    }

    private function node(int $id, string $path): Node&MockObject {
        $node = $this->createMock(Node::class);
        $node->method("getId")->willReturn($id);
        $node->method("getPath")->willReturn($path);
        return $node;
    }

    private function rootFolderWith(Folder $userFolder): IRootFolder&MockObject {
        $rootFolder = $this->createMock(IRootFolder::class);
        $rootFolder->method("getUserFolder")->willReturn($userFolder);
        return $rootFolder;
    }

    private function resolverWith(IRootFolder $rootFolder): RoomFolderResolver {
        return new RoomFolderResolver(
            $this->shareManager,
            $this->groupManager,
            $this->userManager,
            $this->locator,
            $this->appConfig,
            $this->createMock(LoggerInterface::class),
            $rootFolder,
        );
    }

    /**
     * The files of the person who shared the folder: nothing at the recipients'
     * mount point, the folder itself deep in a team folder.
     */
    private function ownerFolder(?Node $atTarget, ?Node $byId): Folder&MockObject {
        $userFolder = $this->createMock(Folder::class);
        if ($atTarget === null) {
            $userFolder->method("get")->willThrowException(new NotFoundException());
        } else {
            $userFolder->method("get")->willReturn($atTarget);
        }
        $userFolder->method("getFirstNodeById")->with(59)->willReturn($byId);
        $userFolder->method("getRelativePath")->willReturnCallback(
            fn (string $path): ?string => str_starts_with($path, "/owner/files/")
                ? substr($path, strlen("/owner/files"))
                : null
        );
        return $userFolder;
    }

    private function groupContaining(bool $isMember): IGroup&MockObject {
        $group = $this->createMock(IGroup::class);
        $group->method("inGroup")->willReturn($isMember);
        return $group;
    }

    private function share(int $status, string $target, bool $nodeExists = true): IShare&MockObject {
        $share = $this->createMock(IShare::class);
        $share->method("getStatus")->willReturn($status);
        $share->method("getNodeId")->willReturn(59);
        $share->method("getTarget")->willReturn($target);
        if ($nodeExists) {
            $share->method("getNode")->willReturn($this->createMock(Node::class));
        } else {
            $share->method("getNode")->willThrowException(new NotFoundException());
        }
        return $share;
    }

    public function testReturnsTheFileIdAndTheMountedPath(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_ACCEPTED, "/FACILITATEURS"));

        $this->assertSame(
            ["status" => "ok", "fileId" => 59, "path" => "/FACILITATEURS", "shareId" => "59"],
            $this->resolver->resolveForUser(self::GROUP_ID, "alice")
        );
    }

    /**
     * Same folder, different mount names per recipient. The file id is identical,
     * which is precisely why the client must use it.
     */
    public function testReportsThePerRecipientPathWhileTheFileIdStaysStable(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")->willReturnCallback(
            fn (string $id, string $uid): IShare => $this->share(
                IShare::STATUS_ACCEPTED,
                $uid === "alice" ? "/Facilitateurs" : "/FACILITATEURS"
            )
        );

        $alice = $this->resolver->resolveForUser(self::GROUP_ID, "alice");
        $bob = $this->resolver->resolveForUser(self::GROUP_ID, "bob");

        $this->assertSame("/Facilitateurs", $alice["path"]);
        $this->assertSame("/FACILITATEURS", $bob["path"]);
        $this->assertSame($alice["fileId"], $bob["fileId"]);
    }

    /**
     * Access is carried by the parent group share. Nextcloud only materialises a
     * per-recipient child row lazily — when the recipient renames, moves or
     * rejects their mount — so STATUS_PENDING is the normal state of a perfectly
     * reachable folder and must NOT be reported as a problem.
     *
     * Reading it as a defect is what produced a wrong diagnosis once already: the
     * ratio of "unaccepted pairs" per share is essentially identical on a healthy
     * deployment (0.50) and on the one reported as broken (0.55).
     */
    public function testTreatsAPendingShareAsReachable(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_PENDING, "/Nouveau dossier"));

        $result = $this->resolver->resolveForUser(self::GROUP_ID, "alice");

        $this->assertSame("ok", $result["status"]);
        $this->assertSame(59, $result["fileId"]);
        $this->assertSame("/Nouveau dossier", $result["path"]);
    }

    /**
     * The one status that really denies access: the recipient dismissed the
     * share, so Nextcloud removed their mount.
     */
    public function testReportsAnExplicitlyRejectedShare(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_REJECTED, "/Nouveau dossier"));

        $result = $this->resolver->resolveForUser(self::GROUP_ID, "alice");

        $this->assertSame("rejected", $result["status"]);
        $this->assertSame(59, $result["fileId"]);
        $this->assertNull($result["path"], "the mount was removed, so there is no path to report");
    }

    public function testReportsANonMemberBeforeLookingAtShares(): void {
        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->method("get")->willReturn($this->groupContaining(false));
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);

        $resolver = new RoomFolderResolver(
            $this->shareManager,
            $groupManager,
            $this->userManager,
            $this->locator,
            $this->appConfig,
            $this->createMock(LoggerInterface::class),
            $this->rootFolder,
        );

        // Any other diagnosis would be misleading: a non-member cannot see the
        // group share at all.
        $this->shareManager->expects($this->never())->method("getShareById");

        $this->assertSame("not-member", $resolver->resolveForUser(self::GROUP_ID, "alice")["status"]);
    }

    /**
     * An accepted share whose folder is gone is the one case the client must not
     * try to repair — a sync would succeed and change nothing.
     */
    public function testReportsADeletedFolder(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_ACCEPTED, "/Nouveau dossier", nodeExists: false));

        $result = $this->resolver->resolveForUser(self::GROUP_ID, "alice");

        $this->assertSame("deleted", $result["status"]);
        $this->assertNull($result["fileId"]);
    }

    public function testReportsNoShareWhenNoFolderIsBound(): void {
        $this->locator->method("findGroupShareIds")->willReturn([]);

        $this->assertSame("no-share", $this->resolver->resolveForUser(self::GROUP_ID, "alice")["status"]);
    }

    public function testReportsNoShareWhenTheGroupDoesNotExist(): void {
        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->method("get")->willReturn(null);

        $resolver = new RoomFolderResolver(
            $this->shareManager,
            $groupManager,
            $this->userManager,
            $this->locator,
            $this->appConfig,
            $this->createMock(LoggerInterface::class),
            $this->rootFolder,
        );

        $this->assertSame("no-share", $resolver->resolveForUser(self::GROUP_ID, "alice")["status"]);
    }

    /**
     * Rebinding a room to another folder leaves the previous share behind, so a
     * reachable folder must win over a stale one whatever the order.
     */
    public function testPrefersAReachableShareOverAStaleOne(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["11", "59"]);
        $this->shareManager->method("getShareById")->willReturnCallback(
            fn (string $id): IShare => $id === "ocinternal:11"
                ? $this->share(IShare::STATUS_ACCEPTED, "/Ancien", nodeExists: false)
                : $this->share(IShare::STATUS_ACCEPTED, "/Nouveau dossier")
        );

        $result = $this->resolver->resolveForUser(self::GROUP_ID, "alice");

        $this->assertSame("ok", $result["status"]);
        $this->assertSame("59", $result["shareId"]);
    }

    public function testSurvivesAShareThatCannotBeResolved(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")->willThrowException(new ShareNotFound());

        $this->assertSame("no-share", $this->resolver->resolveForUser(self::GROUP_ID, "alice")["status"]);
    }

    /**
     * The person who shared the folder has no mount at the recipients' target:
     * they see the folder where it lives. Reporting the target sent them to a
     * path that 404s, "Dossier introuvable" (ComUE, 2026-12-02, folder in a
     * team folder).
     */
    public function testReportsWhereTheFolderLivesForThePersonWhoSharedIt(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_ACCEPTED, "/PFAS documents"));
        $resolver = $this->resolverWith($this->rootFolderWith($this->ownerFolder(
            atTarget: null,
            byId: $this->node(59, "/owner/files/Instituts/Défis/PFAS/PFAS documents"),
        )));

        $this->assertSame(
            ["status" => "ok", "fileId" => 59, "path" => "/Instituts/Défis/PFAS/PFAS documents", "shareId" => "59"],
            $resolver->resolveForUser(self::GROUP_ID, "owner")
        );
    }

    /**
     * Something else answers at the target, e.g. a personal folder of the same
     * name: it must not be taken for the shared one.
     */
    public function testDoesNotTakeAHomonymAtTheTargetForTheSharedFolder(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_ACCEPTED, "/Projet"));
        $resolver = $this->resolverWith($this->rootFolderWith($this->ownerFolder(
            atTarget: $this->node(12, "/owner/files/Projet"),
            byId: $this->node(59, "/owner/files/Equipe/Projet"),
        )));

        $this->assertSame("/Equipe/Projet", $resolver->resolveForUser(self::GROUP_ID, "owner")["path"]);
    }

    public function testFallsBackToTheTargetWhenTheFolderCannotBeLocated(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_ACCEPTED, "/PFAS documents"));
        $resolver = $this->resolverWith($this->rootFolderWith($this->ownerFolder(atTarget: null, byId: null)));

        $this->assertSame("/PFAS documents", $resolver->resolveForUser(self::GROUP_ID, "owner")["path"]);
    }

    public function testFallsBackToTheTargetWhenTheUserFilesCannotBeOpened(): void {
        $this->locator->method("findGroupShareIds")->willReturn(["59"]);
        $this->shareManager->method("getShareById")
            ->willReturn($this->share(IShare::STATUS_ACCEPTED, "/PFAS documents"));
        $rootFolder = $this->createMock(IRootFolder::class);
        $rootFolder->method("getUserFolder")->willThrowException(new \RuntimeException("storage unavailable"));

        $result = $this->resolverWith($rootFolder)->resolveForUser(self::GROUP_ID, "owner");

        $this->assertSame("ok", $result["status"]);
        $this->assertSame("/PFAS documents", $result["path"]);
    }
}
