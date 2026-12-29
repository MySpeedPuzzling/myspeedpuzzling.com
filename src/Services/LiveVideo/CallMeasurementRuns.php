<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Value\CallMeasurementRun;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoProvider;
use SpeedPuzzling\Web\Value\LiveVideoRole;

/**
 * The runs of the call's measuring page: one at a time, in a meeting of its own - never a round's. A phone films and
 * measures (`phone`); a computer of ours sends the made-up pictures and one host's voice (`picture`, `host`). The two find
 * each other here: each says every few seconds that it is there (beat()) and reads the other's word.
 * Everything lives in the cache and ends by itself; end() also takes everybody out of the meeting, so a forgotten tab
 * costs no more minutes.
 */
final readonly class CallMeasurementRuns
{
    public const string PHONE = 'phone';
    public const string PICTURES = 'pictures';
    public const int PICTURES_AT_MOST = 9;

    private const string OPEN = 'call_measurement_open';
    // An hour's run, its joining and a break
    private const int LASTS_SECONDS = 9000;
    private const int BEAT_SECONDS = 20;

    public function __construct(
        private CacheItemPoolInterface $callMeasurementCache,
        private RealtimeKitApi $realtimeKitApi,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function start(string $mode, string $codec, bool $detection): CallMeasurementRun
    {
        $this->end();

        $run = new CallMeasurementRun(
            id: bin2hex(random_bytes(6)),
            meetingId: $this->realtimeKitApi->createMeeting(),
            mode: $mode,
            codec: $codec,
            detection: $detection,
        );
        $this->save(self::OPEN, $run, self::LASTS_SECONDS);

        return $run;
    }

    public function open(null|string $id = null): null|CallMeasurementRun
    {
        $run = $this->callMeasurementCache->getItem(self::OPEN)->get();

        return $run instanceof CallMeasurementRun && ($id === null || $run->id === $id) ? $run : null;
    }

    /**
     * A new person of the run on every call - after a reload too: the old one is gone from the meeting by itself
     *
     * @throws RealtimeKitRequestFailed
     */
    public function key(CallMeasurementRun $run, bool $asHost): LiveVideoKey
    {
        $identity = $asHost ? LiveVideoIdentity::host(bin2hex(random_bytes(8))) : LiveVideoIdentity::newParticipant();
        $role = $asHost ? LiveVideoRole::Host : LiveVideoRole::Puzzler;
        $participant = $this->realtimeKitApi->addParticipant($run->meetingId, $role->value, $identity, $this->expiresOn());

        return new LiveVideoKey(
            provider: LiveVideoProvider::RealtimeKit,
            token: $participant->key,
            identity: $identity,
            room: 'call-measurement',
            voices: ['*'],
        );
    }

    /**
     * @param array<mixed> $says what the other page shows or needs: the step, who sends pictures
     */
    public function beat(CallMeasurementRun $run, string $from, array $says): void
    {
        $this->save(self::beatKey($run, $from), $says, self::BEAT_SECONDS);
    }

    /**
     * @return null|array<mixed> null = that page is not there (any more)
     */
    public function lastBeat(CallMeasurementRun $run, string $from): null|array
    {
        $says = $this->callMeasurementCache->getItem(self::beatKey($run, $from))->get();

        return is_array($says) ? $says : null;
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function end(): void
    {
        $run = $this->open();

        if ($run === null) {
            return;
        }

        foreach (array_keys($this->realtimeKitApi->participants($run->meetingId)) as $participantId) {
            $this->realtimeKitApi->deleteParticipant($run->meetingId, $participantId);
        }

        // Only now: an end that failed on the way can be asked for again
        $this->callMeasurementCache->deleteItem(self::OPEN);
    }

    private function expiresOn(): DateTimeImmutable
    {
        return $this->clock->now()->modify(sprintf('+%d seconds', self::LASTS_SECONDS));
    }

    private function save(string $key, mixed $value, int $seconds): void
    {
        $item = $this->callMeasurementCache->getItem($key);
        $item->set($value);
        $item->expiresAfter($seconds);
        $this->callMeasurementCache->save($item);
    }

    private static function beatKey(CallMeasurementRun $run, string $from): string
    {
        return sprintf('call_measurement_%s_%s', $run->id, $from);
    }
}
