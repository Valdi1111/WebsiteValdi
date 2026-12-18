<?php

namespace App\Tests\ElementagamesBundle\Model\Gift;

use App\ElementagamesBundle\Model\Gift\RedeemCodeRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class RedeemCodeRequestTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function codeProvider(): iterable
    {
        yield 'plain' => ['SP777', 'SP777', true];
        yield 'pasted in lowercase with spaces' => ['  silvergift ', 'SILVERGIFT', true];
        yield 'longest' => [str_repeat('A', 32), str_repeat('A', 32), true];
        yield 'too short' => ['SP7', 'SP7', false];
        yield 'too long' => [str_repeat('A', 33), str_repeat('A', 33), false];
        yield 'dash' => ['SP-777', 'SP-777', false];
        yield 'inner space' => ['SP 777', 'SP 777', false];
        yield 'empty' => ['   ', '', false];
    }

    #[DataProvider('codeProvider')]
    public function testCodesAreNormalizedThenValidated(string $input, string $expected, bool $valid): void
    {
        $request = (new RedeemCodeRequest())->setCode($input);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        self::assertSame($expected, $request->getCode());
        self::assertSame($valid, count($validator->validate($request)) === 0);
    }
}
