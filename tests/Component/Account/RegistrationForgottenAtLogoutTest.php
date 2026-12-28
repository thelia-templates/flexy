<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FlexyBundle\Tests\Component\Account;

use FlexyBundle\Form\CustomerRegisterForm;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The step that completes a registration finds its account in the session. Once the visitor
 * has signed out, nothing of that account is left to the next person on the browser.
 */
final class RegistrationForgottenAtLogoutTest extends WebIntegrationTestCase
{
    private string $previousEmailConfirmation = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousEmailConfirmation = (string) ConfigQuery::read('customer_email_confirmation', '0');
        ConfigQuery::write('customer_email_confirmation', '0');
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('customer_email_confirmation', $this->previousEmailConfirmation);
        static::getContainer()->get('cache.rate_limiter')->clear();

        parent::tearDown();
    }

    public function testTheLastStepOfTheRegistrationIsClosedAfterTheLogout(): void
    {
        $this->register('leaving@example.test');
        self::assertNotNull(CustomerQuery::create()->findOneByEmail('leaving@example.test'));

        $this->client->request('GET', '/customer/informations');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/customer/logout');
        $this->client->request('GET', '/customer/informations');

        self::assertResponseRedirects();
        self::assertStringEndsWith('/customer/register', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function register(string $email): void
    {
        $name = CustomerRegisterForm::getName();
        $page = $this->client->request('GET', '/customer/register');

        $this->client->request('POST', '/customer/register', [
            $name => [
                'firstname' => 'Pat',
                'lastname' => 'Pro',
                'email' => $email,
                'password' => 'Str0ng-Passw0rd!xyz',
                'success_url' => '/customer/informations',
                'error_url' => '',
                '_token' => (string) $page->filter('input[name="'.$name.'[_token]"]')->attr('value'),
            ],
        ]);
    }
}
