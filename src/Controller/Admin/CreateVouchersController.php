<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\FormData\CreateVouchersFormData;
use SpeedPuzzling\Web\FormType\CreateVouchersFormType;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * New vouchers by hand. The codes are shown once, on the list right after (it masks them from then on).
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class CreateVouchersController extends AbstractController
{
    public const string CREATED_CODES_FLASH = 'created_voucher_codes';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly StoreBillingSettings $storeBillingSettings,
    ) {
    }

    #[Route(path: '/admin/vouchers/new', name: 'admin_vouchers_new', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $data = new CreateVouchersFormData();
        $form = $this->createForm(CreateVouchersFormType::class, $data, ['apps_help' => $this->appsHelp()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($data->isNotOver($this->clock->now())) {
                /** @var array<Voucher> $vouchers */
                $vouchers = $this->messageBus->dispatch($data->toMessage())->last(HandledStamp::class)?->getResult() ?? [];

                foreach ($vouchers as $voucher) {
                    $this->addFlash(self::CREATED_CODES_FLASH, $voucher->code);
                }

                return $this->redirectToRoute('admin_vouchers');
            }

            $form->get('validUntil')->addError(new FormError('This day is already over.'));
        }

        return $this->render('admin/create_vouchers.html.twig', [
            'form' => $form,
        ]);
    }

    private function appsHelp(): string
    {
        $levels = static fn (array $percentages): string => $percentages === [] ? 'none' : implode(', ', $percentages) . ' %';

        return sprintf(
            'The website takes any discount. Usable in the apps: iPhone %s, Android %s.',
            $levels($this->storeBillingSettings->discountsIn(Platform::Ios)),
            $levels($this->storeBillingSettings->discountsIn(Platform::Android)),
        );
    }
}
