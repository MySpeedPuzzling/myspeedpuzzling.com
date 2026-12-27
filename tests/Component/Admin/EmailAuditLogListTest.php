<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\Admin\EmailAuditLogList;
use SpeedPuzzling\Web\Entity\EmailAuditLog;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class EmailAuditLogListTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    public function testTheStatusWorksTogetherWithTheAddressAndTheType(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);

        foreach ([['anna', 'welcome', true], ['anna', 'welcome', false], ['anna', 'digest', false], ['ben', 'welcome', false]] as [$name, $type, $sent]) {
            $log = new EmailAuditLog(Uuid::uuid7(), TestClock::now(), $name . '@audit.test', $name . ' ' . $type . ' ' . ($sent ? 'sent' : 'failed'), 'transactional', $type);
            $sent ? $log->markAsSent('message', null, '') : $log->markAsFailed('refused');
            $manager->persist($log);
        }

        $manager->flush();

        $list = $this->createLiveComponent(EmailAuditLogList::class)->set('recipient', 'anna@audit')->set('emailType', 'welcome');
        self::assertSame(['anna welcome failed', 'anna welcome sent'], $this->subjects($list));
        self::assertStringStartsWith('All', $this->chosen($list));

        $list->call('filterByStatus', ['status' => 'failed']);
        self::assertSame(['anna welcome failed'], $this->subjects($list));
        self::assertStringStartsWith('Failed', $this->chosen($list));
        self::assertCount(0, $list->render()->crawler()->filter('select[data-model*="status"]'), 'asked once, by the switch');
    }

    private function chosen(TestLiveComponent $list): string
    {
        return $list->render()->crawler()->filter('[data-testid="email-states"] [aria-pressed="true"]')->text();
    }

    /**
     * @return list<string>
     */
    private function subjects(TestLiveComponent $list): array
    {
        $subjects = $list->render()->crawler()->filter('tbody tr')->each(static fn (Crawler $row): string => (string) (preg_match('/(?:anna|ben) (?:welcome|digest) (?:sent|failed)/', $row->text(), $found) === 1 ? $found[0] : ''));
        sort($subjects);

        return $subjects;
    }
}
