<?php

declare(strict_types=1);

use App\Services\PlacesApiService;
use Core\Controller;
use PHPUnit\Framework\TestCase;

final class MapsKeyStatusTest extends TestCase
{
    private const CHAVE_ATUAL = 'chave-falsa-atual';

    protected function setUp(): void
    {
        if (!defined('CSP_NONCE')) {
            define('CSP_NONCE', 'nonce-de-teste');
        }
    }

    /** valor cifrado com outra APP_KEY, que e o que sobra quando a chave do app muda */
    private function cifradaComOutraChave(): string
    {
        // uma em cada 256 cifras erradas passa pelo preenchimento do cbc e sai
        // como lixo, entao o teste procura uma que de fato nao decifra.
        do {
            $guardada = PlacesApiService::encryptKey('maps-falsa', 'chave-falsa-antiga');
        } while (PlacesApiService::decryptKey($guardada, self::CHAVE_ATUAL) !== null);
        return $guardada;
    }

    public function testSituacaoDaChaveGuardada(): void
    {
        $boa = PlacesApiService::encryptKey('maps-falsa', self::CHAVE_ATUAL);

        $this->assertSame('missing', PlacesApiService::keyStatus(null, self::CHAVE_ATUAL));
        $this->assertSame('missing', PlacesApiService::keyStatus('', self::CHAVE_ATUAL));
        $this->assertSame('ok', PlacesApiService::keyStatus($boa, self::CHAVE_ATUAL));
        $this->assertSame('unreadable', PlacesApiService::keyStatus($this->cifradaComOutraChave(), self::CHAVE_ATUAL));
        $this->assertSame('unreadable', PlacesApiService::keyStatus($boa, ''));
    }

    private function telaDeConfiguracoes(string $situacao): string
    {
        $controller = new class extends Controller {
            public function show(array $data): void
            {
                $this->render('settings/index', $data, 'blank');
            }
        };
        ob_start();
        try {
            $controller->show([
                'tenant'          => ['id' => 1, 'name' => 'Teste', 'slug' => 't', 'payment_cutoff_day' => 20],
                'gmaps_key_status' => $situacao,
                'csrf_token'      => 'x',
            ]);
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testTelaNaoDizQueEstaConfiguradaAChaveQueNaoDecifra(): void
    {
        $html = $this->telaDeConfiguracoes('unreadable');

        $this->assertStringNotContainsString('Chave configurada', $html);
        $this->assertStringContainsString('não pode mais ser lida', $html);
    }

    public function testTelaMostraAChaveBoaEAFalta(): void
    {
        $this->assertStringContainsString('Chave configurada', $this->telaDeConfiguracoes('ok'));
        $this->assertStringContainsString('Nenhuma chave configurada', $this->telaDeConfiguracoes('missing'));
    }
}
