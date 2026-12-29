<?php

use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapFake;
use NFePHP\CTe\Complements;
use NFePHP\CTe\Common\Standardize;
use NFePHP\CTe\Tools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Assinatura, validação do grupo do modal, SVC, envio dos mesmos bytes e protocolo. */
class EnvioAssinadoTest extends TestCase
{
    /** @var string|null */
    private static $pfx;

    private function tools($uf = 'MG', $tpAmb = 2, $schemes = 'PL_CTe_400_RTC')
    {
        if (self::$pfx === null) {
            $chave = openssl_pkey_new(['private_key_bits' => 2048]);
            $csr = openssl_csr_new(['commonName' => 'EMITENTE TESTE:11222333000181'], $chave);
            openssl_pkcs12_export(openssl_csr_sign($csr, null, $chave, 1), self::$pfx, $chave, 'teste');
        }
        $tools = new Tools(json_encode([
            'atualizacao' => '2026-12-29 00:00:00', 'tpAmb' => $tpAmb, 'razaosocial' => 'EMITENTE TESTE',
            'siglaUF' => $uf, 'cnpj' => '11222333000181', 'schemes' => $schemes, 'versao' => '4.00',
        ]), Certificate::readPfx(self::$pfx, 'teste'));
        $tools->loadSoapClass(new SoapFake());
        return $tools;
    }

    private static function xml($nome)
    {
        return file_get_contents(__DIR__ . "/fixtures/$nome.xml");
    }

    private static function trocar($xml, $de, $para)
    {
        $novo = preg_replace($de, $para, $xml, -1, $n);
        self::assertGreaterThan(0, $n, "padrão $de não encontrado");
        return $novo;
    }

    private static function valor($xml, $tag)
    {
        $dom = new DOMDocument();
        $dom->loadXML($xml);
        $node = $dom->getElementsByTagName($tag)->item(0);
        return $node ? $node->nodeValue : null;
    }

    private static function chave($xml)
    {
        preg_match('/Id="CTe(\w{44})"/', $xml, $m);
        return $m[1];
    }

    public static function documentos()
    {
        return ['cte' => ['cte'], 'cteOS' => ['cteOS'], 'cteSimp' => ['cteSimp']];
    }

    #[DataProvider('documentos')]
    public function test_acentosEmUtf8MesmoSemDeclaracao($nome)
    {
        $semDeclaracao = preg_replace('/<\?xml.*?\?>/', '', self::xml($nome));
        $assinado = $this->tools()->signCTe($semDeclaracao);

        $this->assertStringNotContainsString('&#', $assinado);
        $this->assertStringContainsString('São Paulo', $assinado);
    }

    #[DataProvider('documentos')]
    public function test_enviaOsMesmosBytes($nome)
    {
        $tools = $this->tools();
        $assinado = $tools->signCTe(self::xml($nome));
        $tools->sefazEnviaAssinado($assinado);

        $this->assertStringEndsWith($tools->lastRequest, $assinado);
        $this->assertSame($nome === 'cteOS' ? 67 : 57, $tools->model());
    }

    #[DataProvider('documentos')]
    public function test_svcTrocaChaveEQrCodeAntesDoEnvio($nome)
    {
        $tools = $this->tools();
        $normal = $tools->signCTe(self::xml($nome));
        $tools->contingency->activate('MG', 'SEFAZ de origem indisponivel', 'SVSP');
        $svc = $tools->prepareContingency($normal);

        $this->assertSame('8', self::valor($svc, 'tpEmis'));
        $this->assertNotSame(self::chave($normal), self::chave($svc));
        $this->assertStringContainsString('chCTe=' . self::chave($svc), self::valor($svc, 'qrCodCTe'));
        $this->assertStringNotContainsString(self::chave($normal), $svc);
        $tools->sefazEnviaAssinado($svc);
        $this->assertStringEndsWith($tools->lastRequest, $svc);
    }

    public function test_recusaTpEmisDiferenteDoModoAtivo()
    {
        $tools = $this->tools();
        $assinado = $tools->signCTe(self::xml('cte'));
        $tools->contingency->activate('MG', 'SEFAZ de origem indisponivel', 'SVSP');

        $this->expectExceptionMessage('tpEmis');
        $tools->sefazEnviaAssinado($assinado);
    }

    public function test_recusaAmbienteDiferente()
    {
        $assinado = $this->tools()->signCTe(self::xml('cte'));

        $this->expectExceptionMessage('ambiente');
        $this->tools('MG', 1)->sefazEnviaAssinado($assinado);
    }

    public function test_qrCodeSegueOAmbienteAtivo()
    {
        $tools = $this->tools('SP', 1);
        $tools->setEnvironment(2);
        $qr = self::valor($tools->signCTe(self::xml('cte')), 'qrCodCTe');

        $this->assertStringContainsString('homologacao', $qr);
    }

    public function test_recusaSemAssinatura()
    {
        $this->expectExceptionMessage('assinado');
        $this->tools()->sefazEnviaAssinado(self::xml('cte'));
    }

    public function test_recusaGrupoDoModalTrocado()
    {
        $xml = self::trocar(self::xml('cte'), '#<modal>01</modal>#', '<modal>02</modal>');

        $this->expectExceptionMessage('exige o grupo [aereo]');
        $this->tools()->signCTe($xml);
    }

    public function test_recusaGrupoDoModalInvalido()
    {
        $xml = self::trocar(self::xml('cte'), '#<rodo>.*</rodo>#s', '<rodo><RNTRC>1</RNTRC></rodo>');

        $this->expectException(\NFePHP\Common\Exception\ValidatorException::class);
        $this->tools()->signCTe($xml);
    }

    public function test_osNaoRodoviarioRecusaInfModal()
    {
        $xml = self::trocar(self::xml('cteOS'), '#<modal>01</modal>#', '<modal>02</modal>');
        try {
            $this->tools()->signCTe($xml);
            $this->fail('aceitou infModal fora do rodoviário');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('não aceita o grupo infModal', $e->getMessage());
        }
        $semGrupo = self::trocar($xml, '#<infModal.*</infModal>#s', '');
        $this->assertNotEmpty($this->tools()->signCTe($semGrupo));
    }

    public function test_osRodoviarioDePessoasExigeInfModal()
    {
        $xml = self::trocar(self::xml('cteOS'), '#<infModal.*</infModal>#s', '');

        $this->expectExceptionMessage('Falta o grupo do modal');
        $this->tools()->signCTe($xml);
    }

    public function test_pacoteDeSchemasInexistente()
    {
        $this->expectExceptionMessage('não existe');
        $this->tools('MG', 2, 'PL_INEXISTENTE');
    }

    public function test_eventoPreparadoNaoTransmite()
    {
        $tools = $this->tools();
        $chave = self::chave(self::xml('cte'));
        $tools->prepareEventsOnly();
        $evento = $tools->sefazCancela($chave, 'Erro na emissao do documento', '131260000000001');
        $this->assertSame('', $tools->lastRequest);

        $tools->sefazEnviaEvento($evento);
        $this->assertSame($evento, $tools->lastRequest);
    }

    public function test_eventoComDetalheInvalido()
    {
        $this->expectException(\NFePHP\Common\Exception\ValidatorException::class);
        $this->tools()->sefazCancela(self::chave(self::xml('cte')), 'curta', '131260000000001');
    }

    private static function retorno($xml, array $troca = [])
    {
        $v = $troca + [
            'tpAmb' => '2', 'chCTe' => self::chave($xml), 'nProt' => '131260000000001',
            'digVal' => self::valor($xml, 'DigestValue'), 'cStat' => '100',
        ];
        return '<retCTe xmlns="http://www.portalfiscal.inf.br/cte" versao="4.00"><protCTe versao="4.00"><infProt>'
            . "<tpAmb>{$v['tpAmb']}</tpAmb><verAplic>1</verAplic><chCTe>{$v['chCTe']}</chCTe>"
            . "<dhRecbto>2026-12-29T10:00:00-03:00</dhRecbto><nProt>{$v['nProt']}</nProt><digVal>{$v['digVal']}</digVal>"
            . "<cStat>{$v['cStat']}</cStat><xMotivo>x</xMotivo></infProt></protCTe></retCTe>";
    }

    #[DataProvider('documentos')]
    public function test_protocolo($nome)
    {
        $assinado = $this->tools()->signCTe(self::xml($nome));
        $proc = Complements::toAuthorize($assinado, self::retorno($assinado));

        $this->assertSame($nome . 'Proc', (new Standardize())->whichIs($proc));
        $this->assertStringContainsString('<nProt>131260000000001</nProt>', $proc);
    }

    public static function protocolosRuins()
    {
        return [
            'chave' => [['chCTe' => str_repeat('1', 44)]], 'ambiente' => [['tpAmb' => '1']], 'digest' => [['digVal' => 'x']],
            'sem protocolo' => [['nProt' => '']], 'denegado' => [['cStat' => '110']], 'rejeitado' => [['cStat' => '204']],
        ];
    }

    #[DataProvider('protocolosRuins')]
    public function test_recusaProtocolo(array $troca)
    {
        $assinado = $this->tools()->signCTe(self::xml('cte'));

        $this->expectException(\NFePHP\CTe\Exception\DocumentsException::class);
        Complements::toAuthorize($assinado, self::retorno($assinado, $troca));
    }

    /** O retorno precisa ser do evento enviado. */
    public function testRetornoDeOutroEventoEhRecusado(): void
    {
        $chave = str_repeat('1', 44);
        $evento = "<eventoCTe versao=\"4.00\"><infEvento><tpAmb>2</tpAmb><chCTe>$chave</chCTe><tpEvento>110110</tpEvento><nSeqEvento>001</nSeqEvento></infEvento></eventoCTe>";
        $retorno = static fn (string $ch, string $amb, string $tp, string $seq): string => "<retEventoCTe versao=\"4.00\"><infEvento><tpAmb>$amb</tpAmb><cStat>135</cStat><xMotivo>ok</xMotivo>"
            . "<chCTe>$ch</chCTe><tpEvento>$tp</tpEvento><nSeqEvento>$seq</nSeqEvento></infEvento></retEventoCTe>";
        self::assertStringContainsString('<procEventoCTe', Complements::toAuthorize($evento, $retorno($chave, '2', '110110', '1')));
        foreach ([[str_repeat('2', 44), '2', '110110', '1'], [$chave, '1', '110110', '1'], [$chave, '2', '110111', '1'], [$chave, '2', '110110', '2']] as $outro) {
            try {
                Complements::toAuthorize($evento, $retorno(...$outro));
                self::fail('aceitou o retorno de outro evento');
            } catch (\NFePHP\CTe\Exception\DocumentsException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
