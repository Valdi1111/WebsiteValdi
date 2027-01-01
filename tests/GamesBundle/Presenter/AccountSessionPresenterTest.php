<?php

namespace App\Tests\GamesBundle\Presenter;

use App\GamesBundle\Presenter\AccountSessionPresenter;
use PHPUnit\Framework\TestCase;

class AccountSessionPresenterTest extends TestCase
{
    public function testALostSessionAsksForALogin(): void
    {
        $embed = AccountSessionPresenter::lost('HoYoLAB', 'HoYoverse', 7, 'Check-in is paused until then.', new \DateTimeImmutable('2027-01-01'));

        $this->assertSame('HoYoLAB Session Expired', $embed->getTitle());
        $this->assertSame('HoYoLAB refused the session of account #7: log in again on the site (Re-login). Check-in is paused until then.', $embed->getDescription());
        $this->assertSame('HoYoverse account', $embed->getFooterText());
    }

    public function testARestoredSession(): void
    {
        $embed = AccountSessionPresenter::restored('Gryphline', 'Gryphline', 7, new \DateTimeImmutable('2027-01-01'));

        $this->assertSame(['Gryphline Session Restored', 'The session of Gryphline account #7 is working again.'], [$embed->getTitle(), $embed->getDescription()]);
    }
}
