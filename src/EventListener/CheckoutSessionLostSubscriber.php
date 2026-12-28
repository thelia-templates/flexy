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

namespace FlexyBundle\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\SecurityContext;

/**
 * A buyer whose session ended while a step of the checkout was on screen: the step would draw itself
 * again for nobody, with no address and an empty cart. The live request is sent to the page of the
 * step instead, which leads where it leads anyone without a session, and back once signed in.
 */
final readonly class CheckoutSessionLostSubscriber implements EventSubscriberInterface
{
    /** The live components only drawn for an identified buyer, and the page of their step. */
    private const array ROUTES = [
        'Organisms:Delivery:Base' => 'checkout_delivery',
        'Organisms:DeliveryMode:Home' => 'checkout_delivery',
        'Organisms:DeliveryMode:Store' => 'checkout_delivery',
        'Organisms:DeliveryMode:Pickup' => 'checkout_delivery',
        'Organisms:DeliveryDatePicker:Base' => 'checkout_delivery',
        'Forms:PickupSearch:Base' => 'checkout_delivery',
        'Organisms:Payment:Base' => 'checkout_payment',
        'Organisms:Invoice:Base' => 'checkout_payment',
    ];

    public function __construct(
        private SecurityContext $securityContext,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the router (32), so that the component of the request is known.
        return [KernelEvents::REQUEST => ['onRequest', 16]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $route = self::ROUTES[$event->getRequest()->attributes->get('_live_component', '')] ?? null;

        // The live component package turns the redirection into the one its script follows.
        if (null !== $route && $event->isMainRequest() && !$this->securityContext->hasCustomerUser()) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate($route)));
        }
    }
}
