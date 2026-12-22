<?php

declare(strict_types=1);

namespace OCA\Watcha\Tests\Unit;

use OCA\Watcha\RoomGroup;
use PHPUnit\Framework\TestCase;

class RoomGroupTest extends TestCase {

    public function testBuildIdPrefixesTheRoomId(): void {
        $this->assertSame(
            "c4d96a06b7_!LaAcXIakmvSjMbNoeu:equipes.villeurbanne.fr",
            RoomGroup::buildId("!LaAcXIakmvSjMbNoeu:equipes.villeurbanne.fr")
        );
    }

    /**
     * Nextcloud refuses group ids longer than 64 characters and Synapse
     * truncates to match; the two must agree or the room ends up with two
     * groups and its resources become invisible to part of its members.
     */
    public function testBuildIdTruncatesToNextcloudLimit(): void {
        $roomId = "!" . str_repeat("a", 40) . ":a-very-long-server-name.example.org";
        $groupId = RoomGroup::buildId($roomId);

        $this->assertSame(RoomGroup::ID_MAX_LENGTH, strlen($groupId));
        $this->assertSame(substr(RoomGroup::ID_PREFIX . $roomId, 0, 64), $groupId);
    }

    public function testBuildIdHonoursACustomPrefix(): void {
        $this->assertSame(
            "0123456789_!room:example.org",
            RoomGroup::buildId("!room:example.org", "0123456789_")
        );
    }

    public function testIsRoomGroupIdAcceptsRoomGroups(): void {
        $this->assertTrue(RoomGroup::isRoomGroupId("c4d96a06b7_!abc:example.org"));
        // Any 10-hex prefix, so a deployment that changed the hash still works.
        $this->assertTrue(RoomGroup::isRoomGroupId("0123456789_!abc:example.org"));
    }

    public function testIsLegacyCalendarGroupIdAcceptsASha256Digest(): void {
        // 64 lowercase hex chars, e.g. e16abc8226ac...  measured on the estate.
        $this->assertTrue(RoomGroup::isLegacyCalendarGroupId(str_repeat("a", 64)));
        $this->assertTrue(RoomGroup::isLegacyCalendarGroupId(
            "e16abc8226ac8ee3657785be6a8d524e392c567687a17699f39620779fd56430"
        ));
    }

    public function testIsLegacyCalendarGroupIdRejectsEverythingElse(): void {
        // A room group is never mistaken for a legacy calendar group: the
        // migration cleanup deletes groups, so this boundary must be exact.
        $this->assertFalse(RoomGroup::isLegacyCalendarGroupId("c4d96a06b7_!room:example.org"));
        $this->assertFalse(RoomGroup::isLegacyCalendarGroupId("admin"));
        $this->assertFalse(RoomGroup::isLegacyCalendarGroupId(str_repeat("a", 63))); // too short
        $this->assertFalse(RoomGroup::isLegacyCalendarGroupId(str_repeat("a", 65))); // too long
        $this->assertFalse(RoomGroup::isLegacyCalendarGroupId(str_repeat("A", 64))); // uppercase
        $this->assertFalse(RoomGroup::isLegacyCalendarGroupId("g" . str_repeat("a", 63))); // non-hex
    }

    public function testIsRoomGroupIdRejectsOrdinaryGroups(): void {
        // Ordinary Nextcloud groups must keep their standard, user-controlled
        // sharing behaviour: the listener relies on this to stay out of the way.
        $this->assertFalse(RoomGroup::isRoomGroupId("admin"));
        $this->assertFalse(RoomGroup::isRoomGroupId("Direction générale"));
        // Right shape but no room id (no leading '!').
        $this->assertFalse(RoomGroup::isRoomGroupId("c4d96a06b7_abc:example.org"));
        // Hash-like but not hex.
        $this->assertFalse(RoomGroup::isRoomGroupId("zzzzzzzzzz_!abc:example.org"));
        // Prefix in the middle rather than at the start.
        $this->assertFalse(RoomGroup::isRoomGroupId("x-c4d96a06b7_!abc:example.org"));
    }

    public function testCountSharesSplitsRoomGroupsFromOrdinaryGroups(): void {
        $this->assertSame(
            ["roomShares" => 3, "roomGroups" => 2, "otherShares" => 2],
            RoomGroup::countShares([
                "c4d96a06b7_!a:example.org",
                "admin",
                "c4d96a06b7_!b:example.org",
                // a second file shared with the same room
                "c4d96a06b7_!a:example.org",
                "partner",
            ])
        );
        $this->assertSame(
            ["roomShares" => 0, "roomGroups" => 0, "otherShares" => 0],
            RoomGroup::countShares([])
        );
    }
}
