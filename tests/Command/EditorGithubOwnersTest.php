<?php

namespace App\Tests\Command;

use App\Command\EditorsBuildCommand;
use PHPUnit\Framework\TestCase;

/** A GitHub account under another name than its editor's (RM3995): kept when it publishes mostly its modules. */
final class EditorGithubOwnersTest extends TestCase
{
    public function testPublishesMostly(): void
    {
        self::assertTrue(EditorsBuildCommand::publishesMostly(27, 27));   // a personal account
        self::assertTrue(EditorsBuildCommand::publishesMostly(36, 41));   // ~88 %
        self::assertFalse(EditorsBuildCommand::publishesMostly(13, 32));  // publishes for several editors
        self::assertFalse(EditorsBuildCommand::publishesMostly(2, 2));    // too few to say
        self::assertFalse(EditorsBuildCommand::publishesMostly(0, 0));
    }
}
