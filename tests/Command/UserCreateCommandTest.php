<?php

namespace App\Tests\Command;

use App\Repository\UserRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class UserCreateCommandTest extends DatabaseTestCase
{
    public function testCreatesAdminWithoutPasswordThenSetsIt(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:user:create'));

        $tester->execute(['email' => 'Boss@Acme.example', '--admin' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('sans mot de passe', $tester->getDisplay());

        $users = static::getContainer()->get(UserRepository::class);
        $user = $users->findOneByEmail('boss@acme.example');
        self::assertNotNull($user);
        self::assertTrue($user->isAdmin());
        self::assertFalse($user->hasPassword());

        $tester->setInputs(['short', 'short']);
        self::assertSame(Command::FAILURE, $tester->execute(['email' => 'boss@acme.example', '--ask-password' => true], ['interactive' => true]));

        $tester->setInputs(['a long enough secret', 'a long enough secret']);
        $tester->execute(['email' => 'boss@acme.example', '--ask-password' => true], ['interactive' => true]);
        $tester->assertCommandIsSuccessful();
        static::getContainer()->get('doctrine')->getManager()->clear();
        self::assertTrue($users->findOneByEmail('boss@acme.example')->hasPassword());
    }

    public function testRejectsInvalidEmail(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:user:create'));

        self::assertSame(Command::INVALID, $tester->execute(['email' => 'not-an-email']));
    }
}
