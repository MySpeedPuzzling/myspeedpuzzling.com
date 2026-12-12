<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\Native\NativeWidgetToken;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `native_widget_token()`: the personal widget's token for the signed-in account, '' for a guest
 * (docs/features/mobile-apps/widget.md "Personal widget"). base.html.twig renders it only for an app shell that
 * advertises the bridge component `widget` - never for the web.
 */
final class NativeWidgetTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private Security $security,
        readonly private NativeWidgetToken $widgetToken,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('native_widget_token', $this->token(...)),
        ];
    }

    private function token(): string
    {
        $user = $this->security->getUser();

        return $user instanceof UserAccount ? $this->widgetToken->issue($user) : '';
    }
}
