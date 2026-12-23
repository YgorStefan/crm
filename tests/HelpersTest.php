<?php

use PHPUnit\Framework\TestCase;

class HelpersTest extends TestCase
{
    public function testFormatCurrencyComFloat(): void
    {
        $this->assertSame('R$ 1.234,56', format_currency(1234.56));
    }

    public function testFormatCurrencyComStringBrasileira(): void
    {
        $this->assertSame('R$ 1.234,50', format_currency('1234,5'));
    }

    public function testFormatCurrencyComZero(): void
    {
        $this->assertSame('R$ 0,00', format_currency(0));
    }

    public function testNavLinkAtivoRecebeClasseDeDestaque(): void
    {
        $html = navLink('/clients', '<svg></svg>', 'Clientes', '/clients');
        $this->assertStringContainsString('bg-indigo-50', $html);
        $this->assertStringContainsString(APP_URL . '/clients', $html);
    }

    public function testTelefoneFixoECelularSaemComOsDigitosNoLugar(): void
    {
        $this->assertSame('(41) 3333-4444', format_phone('4133334444'));
        $this->assertSame('(41) 99999-0000', format_phone('41999990000'));
    }

    public function testTelefoneForaDoPadraoSaiComoFoiDigitado(): void
    {
        $this->assertSame('+1 555 0100', format_phone('+1 555 0100'));
        $this->assertNull(format_phone(null));
    }

    public function testInicialDoNomeAcentuadoSaiInteira(): void
    {
        $this->assertSame('É', name_initial('érica'));
        $this->assertSame('A', name_initial(' ana'));
        $this->assertSame('', name_initial(''));
    }

    public function testInicialSaiEscapadaParaATela(): void
    {
        $this->assertSame('&lt;', name_initial('<script>'));
    }

    public function testNavLinkInativoNaoRecebeClasseDeDestaque(): void
    {
        $html = navLink('/clients', '<svg></svg>', 'Clientes', '/tasks');
        $this->assertStringNotContainsString('bg-indigo-50', $html);
    }

    public function testNavLinkAtivoPorPrefixoDeSubrota(): void
    {
        $html = navLink('/clients', '<svg></svg>', 'Clientes', '/clients/5/edit');
        $this->assertStringContainsString('bg-indigo-50', $html);
    }
}
