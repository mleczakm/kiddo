<?php

declare(strict_types=1);

namespace App\Tests\Functional\Feedback;

use App\Entity\User;
use App\Tests\Assembler\UserAssembler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('functional')]
final class FeedbackHttpTest extends WebTestCase
{
    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAParentRatesFromTheFloatingButtonOnceAndAnAdminSeesItWithoutTheirName(): void
    {
        // every account up front: a request resets the test container's entity manager
        $parent = $this->user('ocena-http@example.com', 'Rodzic Testowy');
        $other = $this->user('obcy-http@example.com', 'Obcy');
        $admin = $this->user('admin-http@example.com', 'Admin', 'ROLE_ADMIN');
        $this->client->loginUser($parent);

        $crawler = $this->client->request('GET', '/opinia/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-feedback-widget]');
        $form = $crawler->filter('form[method="post"]')->first()->form();
        $form->setValues(['score' => '9', 'comment' => '<b>Świetna strona</b>']);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $receipt = (string) $this->client->getResponse()->headers->get('Location');
        static::assertMatchesRegularExpression('#^/opinia/[0-9A-HJKMNP-TV-Z]{26}$#', $receipt);
        $this->client->submit($form);
        static::assertSame(
            $receipt,
            $this->client->getResponse()->headers->get('Location'),
            'a resent form is the same rating',
        );
        $this->client->request('GET', $receipt);
        self::assertSelectorExists('[data-feedback-thanks]');

        $this->client->request('GET', '/admin/opinie-klientow');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($other);
        $this->client->request('GET', $receipt);
        self::assertResponseStatusCodeSame(404);

        $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/opinie-klientow?days=7');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        static::assertStringContainsString('&lt;b&gt;Świetna strona&lt;/b&gt;', $html);
        static::assertStringNotContainsString('Rodzic Testowy', $html);
        static::assertStringNotContainsString('ocena-http@example.com', $html);
        self::assertSelectorNotExists('[data-feedback-widget]');
    }

    public function testOptOutNeedsAValidTokenAndRedirectsOnlyWithinTheSite(): void
    {
        $parent = $this->user('optout-http@example.com', 'Rodzic');
        $this->client->loginUser($parent);
        $crawler = $this->client->request('GET', '/opinia/new');
        $token = (string) $crawler->filter('form[action$="/opinia-ustawienia"] input[name="_token"]')->attr('value');

        $forged = ['return' => '/profil'];
        $forged['_token'] = strrev($token);
        $this->client->request('POST', '/opinia-ustawienia', $forged);
        $this->client->request('GET', '/opinia/new');
        self::assertSelectorTextContains('main', 'Nie proś mnie o oceny');

        $this->client->request('POST', '/opinia-ustawienia', ['_token' => $token, 'return' => '//evil.example']);
        self::assertResponseRedirects('/opinia/new', 303);
        $this->client->request('GET', '/opinia/new');
        self::assertSelectorTextContains('main', 'Włącz prośby o ocenę');
    }

    private function user(string $email, string $name, string ...$roles): User
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = UserAssembler::new()
            ->withEmail($email)
            ->withName($name)
            ->withRoles(...self::rolesOrCustomer($roles))
            ->assemble();
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /**
     * @param array<string> $roles
     *
     * @return array<string>
     */
    private static function rolesOrCustomer(array $roles): array
    {
        return $roles === [] ? ['ROLE_USER'] : $roles;
    }
}
