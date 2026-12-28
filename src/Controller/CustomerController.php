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

namespace FlexyBundle\Controller;

use FlexyBundle\Form\CustomerInformationsForm;
use FlexyBundle\Form\CustomerRegisterForm;
use FlexyBundle\Form\CustomerUpdateForm;
use FlexyBundle\Service\GuestCheckoutGate;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Thelia\Core\Event\DefaultActionEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\Authentication\CustomerUsernamePasswordFormAuthenticator;
use Thelia\Core\Security\Exception\CustomerNotConfirmedException;
use Thelia\Core\Security\Exception\WrongPasswordException;
use Thelia\Domain\Addressing\Service\AddressService;
use Thelia\Domain\Customer\DTO\CustomerRegisterDTO;
use Thelia\Domain\Customer\Exception\CustomerNotEnabledException;
use Thelia\Domain\Customer\Service\AuthenticationReturnUrl;
use Thelia\Domain\Customer\Service\CustomerAuthenticator;
use Thelia\Domain\Customer\Service\CustomerCodeManager;
use Thelia\Domain\Customer\Service\CustomerRegistrationService;
use Thelia\Domain\Customer\Service\CustomerUpdateService;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\Marketing\Service\NewsletterSubscriber;
use Thelia\Form\BaseForm;
use Thelia\Form\CustomerLogin;
use Thelia\Form\Exception\FormValidationException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Tools\RememberMeTrait;

#[Route('/customer', name: 'customer_')]
class CustomerController extends FlexyController
{
    use RememberMeTrait;

    #[Route('/login', name: 'login', methods: ['GET'])]
    public function login(AuthenticationReturnUrl $authenticationReturnUrl): Response
    {
        // Remembered rather than only posted with the form: a wrong password, a detour
        // through the registration form or the activation code all come back to this page
        // without the parameter, and the page the visitor left has to survive that.
        $authenticationReturnUrl->capture();

        if ($this->getSecurityContext()->hasAuthenticatedCustomerUser()) {
            return $this->generateRedirect($authenticationReturnUrl->consume($this->generateUrl('account_index')));
        }

        // The form carries the destination as well, so that a cached sign-in page still
        // knows it: "/customer/login?redirect=/checkout/cart" and "/customer/login" are
        // two URLs, each cached with the field it rendered.
        return $this->render('login', ['returnUrl' => $authenticationReturnUrl->requested()]);
    }

    #[Route('/login', name: 'login_action', methods: ['POST'])]
    public function loginAction(
        EventDispatcherInterface $eventDispatcher,
        CustomerAuthenticator $customerLoginProcessor,
        SessionInterface $session,
        GuestCheckoutGate $guestCheckoutGate,
        AuthenticationReturnUrl $authenticationReturnUrl,
    ): ?Response {
        // A guest holds a session customer but no account: signing in is exactly what
        // they are here to do, and turning them away would leave the "log in" block of
        // the identification page unusable.
        if ($this->getSecurityContext()->hasAuthenticatedCustomerUser()) {
            return $this->generateRedirect('/');
        }

        $request = $this->getRequest();
        /** @var CustomerLogin $customerLoginForm */
        $customerLoginForm = $this->createForm(CustomerLogin::class);
        $message = null;

        try {
            $form = $this->validateForm($customerLoginForm, 'post');

            if (0 === (int) $form->get('account')->getData() && 0 === $form->get('email')->getErrors()->count()) {
                return $this->generateRedirect(
                    $this->generateUrl('customer_register', ['email' => $form->get('email')->getData()])
                );
            }

            try {
                $authenticator = new CustomerUsernamePasswordFormAuthenticator($request, $customerLoginForm);

                /** @var Customer $customer */
                $customer = $authenticator->getAuthentifiedUser();

                $customerLoginProcessor->processLogin($customer);

                // The session may have been carrying someone with no account a moment
                // ago: their tracking token, the addresses they typed in the checkout.
                // The login replaces the customer it holds and none of that, and whoever
                // just signed in is not necessarily the person who left it behind.
                $guestCheckoutGate->markAsAuthenticated();

                if ((int) $form->get('remember_me')->getData() > 0) {
                    $this->createRememberMeCookie(
                        $customer,
                        $this->getRememberMeCookieName(),
                        $this->getRememberMeCookieExpiration()
                    );
                }

                return $this->redirectAfterSignIn($authenticationReturnUrl, $customerLoginForm);
            } catch (UserNotFoundException|WrongPasswordException) {
                // Both cases must be indistinguishable: a message specific to an unknown
                // email would tell an attacker which addresses have an account here.
                $message = $this->getTranslator()->trans('Wrong email or password. Please try again');
            } catch (CustomerNotConfirmedException $e) {
                // The password has been checked before this point, so the visitor owns
                // the account: put it back in the activation flow the registration uses,
                // send a fresh code and take them to the page that asks for it. Saying
                // "check your mailbox" on the login page left them with no way in, since
                // registering again with the same address is refused.
                $customer = $e->getUser();

                if ($customer instanceof Customer) {
                    $session->set('registration_customer_id', $customer->getId());

                    $eventDispatcher->dispatch(
                        new CustomerEvent($customer),
                        TheliaEvents::SEND_ACCOUNT_CONFIRMATION_EMAIL
                    );

                    $this->addFlash(
                        'information',
                        $this->translator->trans('Your account is not yet confirmed. A new activation code has been sent to your email address.')
                    );

                    return $this->generateRedirect($this->generateUrl('customer_activation'));
                }

                $message = $this->translator->trans(
                    'Your account is not yet confirmed. A confirmation email has been sent to your email address, please check your mailbox'
                );
            } catch (CustomerNotEnabledException $e) {
                // Raised by the core with a message already translated for the visitor.
                $message = $e->getMessage();
            } catch (AccountStatusException|CustomUserMessageAuthenticationException $e) {
                // A sign-in refused after the password check, by the core or by a module listening to
                // CUSTOMER_LOGIN (an account that may not sign in by itself, a closed account). Their
                // message key is meant for the visitor; any other failure still ends in an error page.
                $message = $this->getTranslator()->trans($e->getMessageKey(), $e->getMessageData());
            }
        } catch (FormValidationException $e) {
            $message = $this->getTranslator()->trans('Please check your input: %s', ['%s' => $e->getMessage()]);
        }

        $customerLoginForm->setErrorMessage($message);
        $this->getParserContext()->addForm($customerLoginForm);

        if ($customerLoginForm->hasErrorUrl()) {
            return $this->generateErrorRedirect($customerLoginForm);
        }

        return $this->generateRedirect($this->generateUrl('customer_login'));
    }

    #[Route('/register', name: 'register', methods: ['GET'])]
    public function register(AuthenticationReturnUrl $authenticationReturnUrl, SessionInterface $session): Response
    {
        $authenticationReturnUrl->capture();

        // Without this, a logged-in visitor creates a second, orphaned Customer row and the
        // informations step then writes onto their original account. A registration under
        // way is the exception: its first step signs the visitor in, so coming back to this
        // page (a reload, the stepper) belongs to the step that follows.
        if ($this->getSecurityContext()->hasAuthenticatedCustomerUser()) {
            return $this->generateRedirect($this->generateUrl(
                null !== $session->get('registration_customer_id') ? 'customer_informations' : 'account_index'
            ));
        }

        // Handed to the form so that its POST carries the destination too: a cached
        // registration page would not have run this controller to remember it.
        return $this->render('register', ['returnUrl' => $authenticationReturnUrl->requested()]);
    }

    #[Route('/register', name: 'register_create', methods: ['POST'])]
    public function registerCreate(
        CustomerRegistrationService $customerRegistrationProcessor,
        SessionInterface $session,
        LangService $langService,
        CustomerAuthenticator $customerLoginProcessor,
        GuestCheckoutGate $guestCheckoutGate,
        AuthenticationReturnUrl $authenticationReturnUrl,
    ): RedirectResponse {
        if ($this->getSecurityContext()->hasAuthenticatedCustomerUser()) {
            return $this->generateRedirect('/account');
        }

        $form = $this->createForm(CustomerRegisterForm::class);

        try {
            $formValidated = $this->validateForm($form, Request::METHOD_POST);

            $customer = $customerRegistrationProcessor->registerCustomer(new CustomerRegisterDTO(
                firstname: $formValidated->get('firstname')->getData(),
                lastname: $formValidated->get('lastname')->getData(),
                email: $formValidated->get('email')->getData(),
                password: $formValidated->get('password')->getData(),
                // The language the visitor registered in is only known here. Left out, the
                // account keeps a NULL lang_id and every later message for that customer
                // goes out in the shop default instead.
                langId: $langService->getLang()?->getId(),
            ));

            $session->set('registration_customer_id', $customer->getId());
            $authenticationReturnUrl->capture();

            // A shop that does not confirm email addresses has nothing left to check, so
            // the visitor is signed in right away: the step that follows edits their own
            // address as an authenticated customer, and the registration ends on the page
            // they came from instead of a sign-in form they have just filled in. An account
            // waiting for its activation code stays signed out, as the code is the check.
            if ($customer->getEnable()) {
                $customerLoginProcessor->processLogin($customer);
                $guestCheckoutGate->markAsAuthenticated();
            }

            return $this->generateSuccessRedirect($form);
        } catch (FormValidationException $e) {
            $message = $this->getTranslator()->trans('Please check your input: %s', ['%s' => $e->getMessage()]);
        }

        $form->setErrorMessage($message);
        $this->getParserContext()->addForm($form);

        if ($form->hasErrorUrl()) {
            return $this->generateErrorRedirect($form);
        }

        return $this->generateRedirect($this->generateUrl('customer_register'));
    }

    #[Route('/informations', name: 'informations', methods: ['GET'])]
    public function informations(SessionInterface $session, AuthenticationReturnUrl $authenticationReturnUrl): Response
    {
        $authenticationReturnUrl->capture();

        $customer = $this->retrieveCustomerFromSession($session);

        // Second registration step: it completes the account the first step created, and the
        // activation link it builds needs that account. Reaching it without one means the
        // registration has to start over — a logged-in visitor always has a customer here,
        // since that is the first thing retrieveCustomerFromSession() returns.
        if (null === $customer) {
            return $this->generateRedirect($this->generateUrl('customer_register'));
        }

        return $this->render('customer-informations', [
            'firstname' => $customer->getFirstname(),
            'lastname' => $customer->getLastname(),
        ]);
    }

    #[Route('/informations', name: 'informations_create', methods: ['POST'])]
    public function informationsCreate(
        AddressService $addressService,
        SessionInterface $session,
        NewsletterSubscriber $newsletterProcessor,
        AuthenticationReturnUrl $authenticationReturnUrl,
    ): RedirectResponse {
        $form = $this->createForm(CustomerInformationsForm::class);

        try {
            $formValidated = $this->validateForm($form, 'post');
            $customer = $this->retrieveCustomerFromSession($session);

            if (!$customer instanceof Customer) {
                return $this->generateRedirect($this->generateUrl('customer_register'));
            }

            if ($formValidated->get('newsletter')->getData()) {
                $newsletterProcessor->subscribe($customer);
            }

            $addressService->createAddress($formValidated, $customer);

            if ($customer->getEnable()) {
                // End of the registration: back to whatever the visitor was doing when they
                // were asked for an account, their own account pages by default.
                return $this->redirectAfterSignIn($authenticationReturnUrl, $form);
            }

            // No code is sent here: the account creation of the previous step already
            // mailed one. Sending a second one would invalidate the code the visitor
            // received first, on top of mailing them twice for one registration.
            return $this->generateRedirect($this->generateUrl('customer_activation'));
        } catch (FormValidationException $e) {
            $message = $this->getTranslator()->trans('Please check your input: %s', ['%s' => $e->getMessage()]);
        }

        $form->setErrorMessage($message);
        $this->getParserContext()->addForm($form);

        if ($form->hasErrorUrl()) {
            return $this->generateErrorRedirect($form);
        }

        return $this->generateRedirect($this->generateUrl('customer_informations'));
    }

    // The address being activated comes from the visitor's own session, never from the url:
    // naming it in the url made these two pages answer differently for an address that has
    // an account and for one that does not, which is enough to test whether someone is a
    // customer of the shop, without logging in, one request at a time.
    #[Route('/activation', name: 'activation', methods: ['GET'])]
    public function activation(SessionInterface $session): Response
    {
        $customer = $this->retrievePendingCustomer($session);

        if (!$customer instanceof Customer) {
            // Read through getCustomerUser() rather than hasCustomerUser(): the latter is
            // annotated `@return true` in the core, so PHPStan narrows every call to it.
            return $this->generateRedirect(
                $this->getSecurityContext()->getCustomerUser() instanceof Customer
                    ? $this->generateUrl('account_index')
                    : $this->generateUrl('customer_register')
            );
        }

        return $this->render('customer-activation');
    }

    #[Route('/send-code', name: 'send_code', methods: ['GET'])]
    public function sendCode(CustomerCodeManager $customerCodeProcessor, SessionInterface $session): RedirectResponse
    {
        $customer = $this->retrievePendingCustomer($session);

        if (!$customer instanceof Customer) {
            return $this->generateRedirect($this->generateUrl('customer_register'));
        }

        // Rate limited in the core: past a few requests per address and per client, nothing
        // is sent. The page below says the same thing either way, so a caller cannot use the
        // answer to tell whether a mail actually went out.
        $customerCodeProcessor->requestCode($customer);

        $this->addFlash(
            'information',
            $this->translator->trans('A new activation code has been sent to your email address. Please check your mailbox.')
        );

        return $this->generateRedirect($this->generateUrl('customer_activation'));
    }

    #[Route('/logout', name: 'logout', methods: ['GET'])]
    public function logout(EventDispatcherInterface $eventDispatcher, SessionInterface $session): RedirectResponse
    {
        // The registration steps read it when nobody is signed in: the next person on this
        // browser would be handed the account of the one who has just left.
        $session->remove('registration_customer_id');

        if ($this->getSecurityContext()->hasCustomerUser()) {
            $eventDispatcher->dispatch(new DefaultActionEvent(), TheliaEvents::CUSTOMER_LOGOUT);
        }

        $this->clearRememberMeCookie($this->getRememberMeCookieName());

        return $this->generateRedirect('/');
    }

    #[Route('/update', name: 'update', methods: ['POST'])]
    public function update(CustomerUpdateService $customerUpdateService): RedirectResponse
    {
        $this->checkAuth();

        $customer = $this->getSecurityContext()->getCustomerUser();

        // The email field is read-only unless the shop allows email changes, and Symfony
        // ignores what a disabled field submits. Seeding the form with the current values
        // keeps the address visible when a validation error sends the form back.
        $form = $this->createForm(CustomerUpdateForm::FORM_NAME, data: [
            'firstname' => $customer->getFirstname(),
            'lastname' => $customer->getLastname(),
            'email' => $customer->getEmail(),
        ]);

        try {
            $validatedForm = $this->validateForm($form, Request::METHOD_POST);

            $customerUpdateService->updateCustomer(
                new CustomerRegisterDTO(
                    firstname: $validatedForm->get('firstname')->getData(),
                    lastname: $validatedForm->get('lastname')->getData(),
                    email: $validatedForm->get('email')->getData(),
                ),
                $customer,
            );

            return $this->generateSuccessRedirect($form);
        } catch (FormValidationException $e) {
            $message = $this->translator->trans('Please check your input: %s', ['%s' => $e->getMessage()]);
        }

        $this->logger->error(\sprintf('Error during customer profile update process: %s.', $message));

        $form->setErrorMessage($message);
        $this->parserContext
            ->addForm($form)
            ->setGeneralError($message)
        ;

        if ($form->hasErrorUrl()) {
            return $this->generateErrorRedirect($form);
        }

        return $this->generateRedirectFromRoute('account_index');
    }

    /**
     * Where a visitor goes once the session holds their account.
     *
     * A form that posts a destination of its own decides: the checkout identification step
     * sends the visitor to the delivery step, whatever page they came from. Everything else
     * goes back to the page the sign-in interrupted.
     */
    private function redirectAfterSignIn(AuthenticationReturnUrl $authenticationReturnUrl, ?BaseForm $form = null): RedirectResponse
    {
        $accountIndex = $this->generateUrl('account_index');

        if ($form?->hasSuccessUrl()) {
            $authenticationReturnUrl->forget();

            return $this->generateSuccessRedirect($form) ?? $this->generateRedirect($accountIndex);
        }

        return $this->generateRedirect($authenticationReturnUrl->consume($accountIndex));
    }

    protected function getRememberMeCookieName(): string
    {
        return ConfigQuery::read('customer_remember_me_cookie_name', 'crmcn');
    }

    protected function getRememberMeCookieExpiration(): int
    {
        return (int) ConfigQuery::read('customer_remember_me_cookie_expiration', 2592000);
    }

    // Deliberately narrower than retrieveCustomerFromSession(): the activation flow is about
    // the pending registration alone. A logged-in visitor cannot be unconfirmed — login raises
    // CustomerNotConfirmedException — so resolving the current user here would only serve to
    // render an activation page to someone who has no code to enter.
    private function retrievePendingCustomer(SessionInterface $session): ?Customer
    {
        $customerId = $session->get('registration_customer_id');

        return $customerId ? CustomerQuery::create()->findPk($customerId) : null;
    }

    protected function retrieveCustomerFromSession(SessionInterface $session): ?Customer
    {
        if ($this->getSecurityContext()->hasCustomerUser()) {
            return $this->getSecurityContext()->getCustomerUser();
        }

        $customerId = $session->get('registration_customer_id');

        return $customerId ? CustomerQuery::create()->findPk($customerId) : null;
    }
}
