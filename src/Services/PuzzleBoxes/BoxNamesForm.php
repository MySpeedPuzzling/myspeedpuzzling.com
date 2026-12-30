<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use SpeedPuzzling\Web\FormData\PuzzleNamesFormData;
use SpeedPuzzling\Web\FormType\PuzzleNamesType;
use SpeedPuzzling\Web\Results\PuzzleBoxEditor;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The names of a box on the moderators' card, in the box editor and in the players' "Suggest a change": the names editor of a
 * puzzle, as one field of their forms (admin/_puzzle_box_fields.html.twig). The token is the form's around it.
 */
readonly final class BoxNamesForm
{
    private const string FIELD = 'names';

    public function __construct(
        private FormFactoryInterface $formFactory,
    ) {
    }

    /**
     * @return FormInterface<PuzzleNamesFormData>
     */
    public function of(PuzzleBoxEditor $editor): FormInterface
    {
        return $this->create(PuzzleNamesFormData::fromNames($editor->name, $editor->nameLanguage, $editor->alternativeNames));
    }

    /**
     * @return FormInterface<PuzzleNamesFormData>
     */
    public function ofNames(PuzzleBoxNames $names): FormInterface
    {
        return $this->create(PuzzleNamesFormData::fromNames($names->name, $names->language, $names->others));
    }

    /**
     * @return FormInterface<PuzzleNamesFormData>
     */
    public function sent(Request $request): FormInterface
    {
        return $this->create(new PuzzleNamesFormData())->submit($request->request->all(self::FIELD));
    }

    /**
     * @return FormInterface<PuzzleNamesFormData>
     */
    private function create(PuzzleNamesFormData $data): FormInterface
    {
        return $this->formFactory->createNamed(self::FIELD, PuzzleNamesType::class, $data, ['csrf_protection' => false]);
    }
}
