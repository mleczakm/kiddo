<?php

declare(strict_types=1);

namespace App\Tests\Application\CommandHandler\Notification;

use App\Application\Command\Notification\TransferNotMatchedCommand;
use App\Application\CommandHandler\Notification\TransferNotMatchedHandler;
use App\Entity\FinanceContact;
use App\Entity\Notification;
use App\Entity\Payment;
use App\Tests\Assembler\PaymentAssembler;
use App\Tests\Assembler\TransferAssembler;
use App\Tests\Assembler\UserAssembler;
use Brick\Money\Money;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Zenstruck\Mailer\Test\InteractsWithMailer;

#[Group('functional')]
class TransferNotMatchedHandlerTest extends KernelTestCase
{
    use InteractsWithMailer;

    private TransferNotMatchedHandler $handler;

    private CacheItemPoolInterface $cache;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        $handler = $container->get(TransferNotMatchedHandler::class);
        static::assertInstanceOf(TransferNotMatchedHandler::class, $handler);
        $this->handler = $handler;
        $cache = $container->get('cache.app');
        static::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $this->cache = $cache;

        // Clear any existing cache
        $this->cache->clear();
    }

    public function testSendsNotificationOnlyToFinanceContactsWhenTransferNotMatched(): void
    {
        // Create test admin users
        $admin1 = UserAssembler::new()
            ->withEmail('admin1@example.com')
            ->withName('Admin One')
            ->withRoles('ROLE_ADMIN')
            ->assemble();

        $admin2 = UserAssembler::new()
            ->withEmail('admin2@example.com')
            ->withName('Admin Two')
            ->withRoles('ROLE_ADMIN')
            ->assemble()
            ->setOperationalEmails(false);

        // Create a test transfer
        $transfer = TransferAssembler::new()
            ->withAccountNumber('PL61109010140000071219812874')
            ->withSender('John Doe')
            ->withTitle('Test transfer')
            ->withAmount('100.00')
            ->withTransferredAt($now = Clock::get()->now())
            ->assemble();

        /** @var EntityManagerInterface $em */
        /** @var EntityManagerInterface $em */
        $registry = self::getContainer()->get('doctrine');
        static::assertInstanceOf(\Doctrine\Persistence\ManagerRegistry::class, $registry);
        $em = $registry->getManager();
        $payment = PaymentAssembler::new()
            ->withUser($admin1)
            ->withAmount(Money::of(100, 'PLN'))
            ->withStatus(Payment::STATUS_PENDING)
            ->assemble();
        $em->persist($payment);

        $em->persist($admin1);
        $em->persist($admin2);
        $em->persist(new FinanceContact($admin1));
        $em->persist($transfer);
        $em->flush();

        // Create and handle the command
        $command = new TransferNotMatchedCommand($transfer);
        ($this->handler)($command);

        $this->assertEmailCount(1);

        $emails = $this->mailer()->sentEmails();

        $recipients = array_map(static fn($email) => $email->getTo()[0]->toString(), $emails->all());

        static::assertContains('"Admin One" <admin1@example.com>', $recipients);
        static::assertNotContains('"Admin Two" <admin2@example.com>', $recipients);
        static::assertCount(1, $em->getRepository(Notification::class)->findBy(['user' => $admin1]));
        static::assertCount(0, $em->getRepository(Notification::class)->findBy(['user' => $admin2]));

        // Assert email content
        $email = $emails->first();
        $email->assertSubject('Nie znaleziono dopasowania dla przelewu');
        $email->assertContains(
            'Otrzymaliśmy nowy przelew, którego nie udało się automatycznie dopasować do żadnej płatności',
        );
        $email->assertContains('John Doe');
        $email->assertContains('100.00');
        $email->assertContains($now->format('Y-m-d H:i'));

        // Test caching - should not send another notification
        $this->mailer()->reset();
        ($this->handler)($command);
        static::assertCount(0, $this->mailer()->sentEmails()->all());
    }

    public function testDoesNotSendNotificationWhenNoFinanceContactsExist(): void
    {
        // Create a test transfer
        $transfer = TransferAssembler::new()
            ->withAccountNumber('PL61109010140000071219812874')
            ->withSender('John Doe')
            ->withTitle('Test transfer')
            ->withAmount('100.00')
            ->withTransferredAt(new \DateTimeImmutable('2025-01-01 12:00:00'))
            ->assemble();

        /** @var EntityManagerInterface $em */
        /** @var EntityManagerInterface $em */
        $registry = self::getContainer()->get('doctrine');
        static::assertInstanceOf(\Doctrine\Persistence\ManagerRegistry::class, $registry);
        $em = $registry->getManager();
        $em->persist($transfer);
        $em->flush();

        // Create and handle the command
        $command = new TransferNotMatchedCommand($transfer);
        ($this->handler)($command);

        // Assert no emails were sent
        $this->assertEmailCount(0);
    }

    public function testRejectsTransferThatHasNotBeenPersisted(): void
    {
        $transfer = TransferAssembler::new()->assemble();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Cannot notify about a transfer that has not been persisted.');

        ($this->handler)(new TransferNotMatchedCommand($transfer));
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        $this->cache->clear();
    }
}
