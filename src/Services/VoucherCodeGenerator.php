<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\CouldNotGenerateUniqueCode;
use SpeedPuzzling\Web\Repository\VoucherRepository;

/**
 * Random voucher codes without look-alike characters (no 0/O, 1/I), unique in the database and in the batch
 */
readonly final class VoucherCodeGenerator
{
    private const int MAX_ATTEMPTS = 100;
    private const string CHARACTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private VoucherRepository $voucherRepository,
    ) {
    }

    /**
     * @param array<string> $alreadyGenerated codes of the same batch, not saved yet
     * @throws CouldNotGenerateUniqueCode
     */
    public function generate(int $length, array $alreadyGenerated = []): string
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $code = '';

            for ($i = 0; $i < $length; $i++) {
                $code .= self::CHARACTERS[random_int(0, strlen(self::CHARACTERS) - 1)];
            }

            if (in_array($code, $alreadyGenerated, true) || $this->voucherRepository->codeExists($code)) {
                continue;
            }

            return $code;
        }

        throw new CouldNotGenerateUniqueCode('Could not generate unique voucher code after ' . self::MAX_ATTEMPTS . ' attempts');
    }
}
