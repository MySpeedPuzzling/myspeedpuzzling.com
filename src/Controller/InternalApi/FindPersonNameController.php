<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Services\InternalApi\PersonNamesApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where a person's name stands (docs/features/internal-api.md "A person's name") - changes nothing. A POST, so that the name
 * of somebody who asks to be forgotten is in no address and no access log.
 */
final class FindPersonNameController extends AbstractController
{
    public const int NAME_MAX_LENGTH = 255;

    public function __construct(
        private readonly PersonNamesApi $personNames,
    ) {
    }

    #[Route(path: '/internal-api/person-names/find', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $input = InternalApiInput::fromRequest($request, ['name']);
        $name = $input->string('name', required: true, maxLength: self::NAME_MAX_LENGTH);
        $input->throwIfInvalid();
        assert($name !== null);

        return new JsonResponse($this->personNames->describe($name, $this->personNames->find($name)));
    }
}
