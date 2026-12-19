<?php

use App\Accounting\Money;

class AccountingMoneyTest extends TestCase
{
    public function testCentsFromStringsFloatsAndInts()
    {
        $this->assertSame(1234, Money::cents('12.34'));
        $this->assertSame(1235, Money::cents('12.345'));
        $this->assertSame(-1235, Money::cents('-12.345'));
        $this->assertSame(1234, Money::cents('12.344'));
        $this->assertSame(50, Money::cents('.5'));
        $this->assertSame(1200, Money::cents('12'));
        $this->assertSame(1200, Money::cents(12));
        $this->assertSame(1570, Money::cents(15.7));
        $this->assertSame(-346, Money::cents(-3.46));
        $this->assertSame(0, Money::cents(null));
        $this->assertSame(0, Money::cents(''));
        // A double that isn't exact in binary still lands on the right cent.
        $this->assertSame(30, Money::cents(0.1 + 0.2));
    }

    public function testFormat()
    {
        $this->assertSame('12.34', Money::format(1234));
        $this->assertSame('0.05', Money::format(5));
        $this->assertSame('-0.05', Money::format(-5));
        $this->assertSame('-12.00', Money::format(-1200));
        $this->assertSame('0.00', Money::format(0));
    }

    public function testRejectsText()
    {
        $this->expectException(InvalidArgumentException::class);
        Money::cents('12,34');
    }
}
