<?php

namespace OpenBanking;

use Exception;

class OpenBanking
{

   private $banco = '';
   private $appdevkey = '';
   private $clientid = '';
   private $clientsecret = '';
   private $certificado = '';
   private $chaveprivada = '';
   private $sandbox = false;

   // Armazena a última token processada pelo método obterToken()
   private $tokenEmCache;

   // Tempo em segundos válido da token gerada pelo BB
   private static $ttl_token = 600;
   // Porcentagem tolerável antes de tentar renovar a token (0 a 100). Se ultrapassar, tente renová-la automaticamente. // 0 (zero) -> sempre renova
   // 100 -> tenta usá-la até o final do tempo
   private static $porcentagemtoleravel_ttl_token = 80;
   // Tempo limite para obter resposta de 20 segundos
   private $timeout = 20;

   private $tiporequisicao = '';

   /**
    * Construtor do Consumidor de WebService do BB
    *
    * @param array $params Parâmetros iniciais para construção do objeto
    * @throws Exception Quando o banco não é suportado
    */
   public function __construct(array $params)
   {
      if (isset($params['banco']))
      {
         if (self::getBanco($params['banco']) === false)
         {
            throw new \Exception('Não possui suporte para o banco (' . $params['banco'] . ') ');
         }

         $this->banco = $params['banco'];
      }
      if (isset($params['clientid'])) $this->clientid = trim($params['clientid']);
      if (isset($params['clientsecret'])) $this->clientsecret = trim($params['clientsecret']);

      if (isset($params['certificado']) && \is_file($params['certificado']) && \is_readable($params['certificado'])) $this->certificado = trim($params['certificado']);
      if (isset($params['chaveprivada'])) $this->chaveprivada = trim($params['chaveprivada']);

      if (isset($params['sandbox']) && ((\is_bool($params['sandbox']) && $params['sandbox'] === true) || (int)$params['sandbox'] === 1)) $this->sandbox = true;
      if (isset($params['appdevkey'])) $this->appdevkey = $params['appdevkey'];
      if (isset($params['tiporequisicao'])) $this->tiporequisicao = $params['tiporequisicao'];
   }

   /**
    * Retorna ou confirma se o banco está disponível
    *
    * @param String $codigobanco='' Código do banco para confirmar se eleestá disponível
    * @returns array|bool lista dos bancos disponíveis
    */
   public static function getBanco(String $codigobanco = '')
   {
      $listaBanco = array('001' => '001 - Banco do Brasil', '341' => '341 - Banco Itaú S.A.');
      if ($codigobanco != '' && isset($listaBanco[$codigobanco])) return isset($listaBanco[$codigobanco]);
      elseif ($codigobanco != '') return false;
      else return $listaBanco;
   }

   /**
    * Inicia as configurações do Curl útil para
    * realizar as requisições de token e registro de boleto
    * @param bollean $autorizacao Se for para preparar o CURL para solicitar token
    * @returns resource Curl pré-configurado
    * @throws Exception Quando houver
    */
   private function prepararCurl($autorizacao = false)
   {
      $escopo = '';
      /*Se for solicitar token exibir escopo */
      if ($autorizacao !== false && $this->tiporequisicao == '')
      {
         throw new \Exception('Escopo não configurado para preparar CURL ');
      }
      elseif ($autorizacao !== false)
      {
         switch ($this->tiporequisicao)
         {
            case 'cob.write':
               $escopo = 'cob.write';
               break;
            case 'cob.read':
               $escopo = 'cob.read';
               break;
            case 'pix.write':
               $escopo = 'pix.write';
               break;
            case 'pix.read':
               $escopo = 'pix.read';
               break;
            case 'cobrancas.requisicao':
               $escopo = 'cobrancas.boletos-requisicao';
               break;
            case 'completo':
               $escopo = 'cob.write cob.read pix.read pix.write';
               break;
            case 'cobrancas.info':
            default:
               $escopo = 'cobrancas.boletos-info';
         }
      }
      if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
      {
         \var_dump('prepararCurl');
         \var_dump($autorizacao);
         \var_dump($this->banco);
         \var_dump($this->tiporequisicao);
      }

      try
      {
         $curl = curl_init();
         curl_setopt_array($curl, array(
            //CURLOPT_BINARYTRANSFER => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_POST => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_MAXREDIRS => 10
         ));

         if ($autorizacao === false)
         {
            $tokentemp = $this->obterToken(false);
            if ($tokentemp === false) throw new \Exception('Erro ao obter token para o CURL ');
            if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
            {
               echo "\n" . 'Token: ' . $tokentemp . "\n";
            }
            switch ($this->banco)
            {
               case '001': //x-bb-portal-devx-cnpj-parceiro = 00822602000124
                  curl_setopt_array($curl, array(
                     CURLOPT_HTTPHEADER =>  array(
                        'Authorization: Bearer ' . $tokentemp,
                        'Content-Type: application/json'
                     )
                  ));
                  break;
               case '341':
                  curl_setopt_array($curl, array(
                     CURLOPT_HTTPHEADER =>  array(
                        'Authorization: Bearer ' . $tokentemp,
                        'Content-Type: application/json',
                        'x-itau-apikey: ' . $this->clientid,
                        'x-itau-correlationID: ' . $this->clientid,
                        'x-itau-flowid: ' . $this->gerarGuidV4()
                     )
                  ));
            }
            if ($this->certificado != '')
            {
               if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
               {
                  echo "Tem certificado \n";
               }
               $tipoCertificado = $this->detectarTipoCertificado($this->certificado);

               if ($tipoCertificado === 'P12')
               {
                  if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
                  {
                     echo "Certificado P12 \n";
                     echo  $this->certificado . "\n";
                     echo  "=>>>>>" . $this->chaveprivada . "\n";
                  }
                  // Certificado PFX/P12 - contém certificado + chave privada juntos
                  curl_setopt($curl, CURLOPT_SSLCERT, $this->certificado);
                  curl_setopt($curl, CURLOPT_SSLCERTTYPE, 'P12');
                  curl_setopt($curl, CURLOPT_SSLKEYPASSWD, $this->chaveprivada); // senha do PFX
               }
               else
               {
                  if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
                  {
                     echo "Cetificado de arquivo\n";
                  }
                  // Certificado PEM (CRT) - certificado e chave separados
                  curl_setopt($curl, CURLOPT_SSLCERT, $this->certificado);
                  curl_setopt($curl, CURLOPT_SSLCERTTYPE, 'PEM');
                  curl_setopt($curl, CURLOPT_SSLKEY, $this->chaveprivada); // caminho do .key
                  curl_setopt($curl, CURLOPT_SSLKEYTYPE, 'PEM');
               }

               curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
               curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
            }
         }
         else
         {
            /*Autorização */
            switch ($this->banco)
            {
               case '001':
                  $httpheader = array('Authorization: Basic ' . base64_encode($this->clientid . ':' . $this->clientsecret), 'Cache-Control: no-cache');
                  $postfields = 'grant_type=client_credentials' . ($escopo != '' ? '&scope=' . $escopo : '');
                  break;
               case '341':
                  $httpheader = array('Content-Type:application/x-www-form-urlencoded');
                  $postfields = http_build_query(array('grant_type' => 'client_credentials', 'client_id' => $this->clientid, 'client_secret' => $this->clientsecret));
                  if ($this->certificado == '' || $this->chaveprivada == '')
                  {
                     throw new \Exception('Arquivo certificado e/ou chave privada não definidos');
                  }
                  if ($this->certificado != '')
                  {
                     curl_setopt($curl, CURLOPT_SSLCERT, $this->certificado);
                  }
                  if ($this->chaveprivada != '')
                  {
                     curl_setopt($curl, CURLOPT_SSLKEY, $this->chaveprivada);
                  }
                  break;
            }

            curl_setopt_array($curl, array(
               CURLOPT_URL => $this->getURL('auth'),
               CURLOPT_POSTFIELDS => $postfields,
               CURLOPT_HTTPHEADER => $httpheader
            ));
            if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
            {
               echo $this->getURL('auth'), "\n";
               print_r($postfields);
               print_r($httpheader);
               var_dump($this->clientid);
               var_dump($this->clientsecret);
            }
         }
         return $curl;
      }
      catch (Exception $e)
      {
         throw new \Exception('Erro ao iniciar CURL:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }

   /**
    * Retorna a determinada URL
    * @param String $tipourl Se é autorização(auth), cobranca, pix
    * @returns boll Curl pré-configurado
    * @throws Exception Quando dados inválidos poara URL
    */
   private function getURL($tipourl = false)
   {
      switch ($this->banco)
      {
         //case '001':if ($tipourl=='auth') return $this->sandbox ? 'https://oauth.sandbox.bb.com.br/oauth/token':'https://oauth.bb.com.br/oauth/token';
         case '001':
            if ($tipourl == 'auth') return $this->sandbox ? 'https://oauth.hm.bb.com.br/oauth/token' : 'https://oauth.bb.com.br/oauth/token';
            elseif ($tipourl == 'cobranca') return $this->sandbox ? 'https://api.hm.bb.com.br/cobrancas/v2' : 'https://api.bb.com.br/cobrancas/v2';
            else return $this->sandbox ? 'https://api-pix.hm.bb.com.br/pix/v2' : 'https://api-pix.bb.com.br/pix/v2';
            break;
         case '341':
            if ($tipourl == 'auth') return 'https://sts.itau.com.br/api/oauth/token';
            elseif ($tipourl == 'cobranca') return 'https://api.itau.com.br/cash_management/v2';
            elseif ($tipourl == 'cobrancadetalhe') return 'https://secure.api.cloud.itau.com.br/boletoscash/v2';
            elseif ($tipourl == 'cobrancalista') return 'https://boleto.api.itau.com/boleto/v1';
            elseif ($tipourl == 'pix') return 'https://secure.api.itau/pix_recebimentos/v2';
            else false;
            break;
      }
      throw new \Exception('Dados inválidos para URL');
   }

   /**
    * Inicia as configurações do Curl útil para realizar as requisições
    * @param bool $naousarcache Especifica se o programador aceita ou não obter uma token já salva em cache
    * @returns object|bool Objeto, caso o token foi recebido com êxito, ou false, caso contrário
    * @throws Exception Quando houver
    */
   public function obterToken($naousarcache = true)
   {
      try
      {
         if ($this->tokenEmCache && !$naousarcache) return $this->tokenEmCache;

         $curl = $this->prepararCurl(true);

         $resposta = curl_exec($curl);
         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo "obterToken\n";
            \var_dump($resposta);
         }
         if ($resposta === false)
         {
            $resultado = '<span class="formok">Erro ao obter token:</span>';
            $resultado .= curl_errno($curl) . ' - ';
            $resultado .= curl_error($curl) . ' - ';
            $resultado .= curl_getinfo($curl, CURLINFO_HTTP_CODE);
            throw new \Exception($resultado);
         }
         // Recebe os dados do WebService no formato JSON.
         // Realiza o parse da resposta e retorna.
         // Caso seja um valor vazio ou fora do formato, retorna false.
         $resultado = json_decode($resposta);

         // Se o valor salvo em "$resultado" for um objeto e se existir o atributo "access_token" nele...
         if ($resultado)
         {
            if (isset($resultado->access_token))
            {
               $this->tokenEmCache = $resultado->access_token;
               return $this->tokenEmCache;
            }
            if (isset($resultado->error))
            {
               throw new \Exception($resultado->error . ' => ' . $resultado->error_description);
            }
         }

         return false;
      }
      catch (Exception $e)
      {
         throw new \Exception('Erro token:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }

   /**
    * Regitra o determinado boleto no banco
    * @param array $dados  Dados do para o boleto
    * @returns array|bool Objeto, caso o registro foi recebido com êxito retorna os dados, ou false, caso contrário
    * @throws Exception Quando houver
    */
   public function registrarBoleto(array $dados)
   {
      try
      {
         $campoPossivel = array(
            'idBeneficiario',
            'numeroConvenio',
            'numeroCarteira',
            'numeroVariacaoCarteira',
            'codigoModalidade',
            'dataEmissao',
            'dataVencimento',
            'valorOriginal',
            'valorAbatimento',
            'quantidadeDiasProtesto',
            'diasProtestoUtil',
            'quantidadeDiasNegativacao',
            'orgaoNegativador',
            'indicadorAceiteTituloVencido',
            'numeroDiasLimiteRecebimento',
            'codigoAceite',
            'codigoTipoTitulo',
            'descricaoTipoTitulo',
            'indicadorPermissaoRecebimentoParcial',
            'numeroTituloBeneficiario',
            'campoUtilizacaoBeneficiario',
            'numeroTituloCliente',
            'mensagemBloquetoOcorrencia',
            'desconto' => array('tipo', 'dataExpiracao', 'porcentagem', 'valor'),
            'segundoDesconto' => array('tipo', 'dataExpiracao', 'porcentagem', 'valor'),
            'terceiroDesconto' => array('tipo', 'dataExpiracao', 'porcentagem', 'valor'),
            'protesto' => array('protesto', 'quantidade_dias_protesto'),
            'jurosMora' => array('tipo', 'porcentagem', 'valor'),
            'multa' => array('tipo', 'data', 'porcentagem', 'valor'),
            'pagador' => array('tipoInscricao', 'numeroInscricao', 'nome', 'endereco', 'cep', 'cidade', 'bairro', 'uf', 'telefone'),
            'beneficiarioFinal' => array('tipoInscricao', 'numeroInscricao', 'nome'),
            'indicadorPix'
         );


         $dadosBoleto = array();
         foreach ($campoPossivel as $key => $nome)
         {
            if (is_array($nome))
            {
               if (!isset($dados[$key]) || !is_array($dados[$key])) continue;
               $dadosBoleto[$key] = array();

               foreach ($nome as $nomeinterno)
               {
                  if (isset($dados[$key][$nomeinterno])) $dadosBoleto[$key][$nomeinterno] = $dados[$key][$nomeinterno];
               }
            }
            elseif (isset($dados[$nome])) $dadosBoleto[$nome] = $dados[$nome];
         }

         $curl = $this->prepararCurl();

         $corpoRequisicao = $this->montarCorpoRequisicao($dadosBoleto);

         $encodedData = json_encode($corpoRequisicao);
         if ($encodedData === false)
         {
            throw new \Exception('Erro ao converter dados, evite caracteres especiais:' . json_last_error_msg());
         }

         if (1 == 2 && defined('DIREMPRESA'))
         {
            $dir     = DIREMPRESA . DIRECTORY_SEPARATOR . 'Temporaria';
            $arquivo = $dir . DIRECTORY_SEPARATOR . 'checkboleto.txt';

            $encodedData = json_encode($corpoRequisicao);

            // Garante que a pasta exista
            if (!is_dir($dir))
            {
               mkdir($dir, 0777, true);
            }

            if (!file_exists($arquivo))
            {
               // Cria o arquivo com o conteúdo inicial
               file_put_contents($arquivo, $encodedData . PHP_EOL, LOCK_EX);
            }
            else
            {
               // Adiciona no fim do arquivo
               file_put_contents($arquivo, $encodedData . PHP_EOL, FILE_APPEND | LOCK_EX);
            }
         }
         //$url = $this->getURL('cobranca');
         //$url = $this->getURL('cobranca').'/boletos';
         //$url = $this->getURL('cobranca').'/?gw-dev-app-key='.$this->appdevkey;
         //$url = $this->getURL('cobranca').'/boletos?gw-dev-app-key='.$this->appdevkey.'&indicadorSituacao=A&agenciaBeneficiario=452&contaBeneficiario=123873&codigoEstadoTituloCobranca&dataInicioVencimento=14.09.2021&dataFimVencimento=14.09.2021';
         //$url = $this->getURL('cobranca') . '/boletos/00031285570000003051/?gw-dev-app-key=' . $this->appdevkey . '';

         $url = $this->getURL('cobranca') . '/boletos';
         if ($this->appdevkey != '') $url .= '?gw-dev-app-key=' . $this->appdevkey;

         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo "\n" . $encodedData . "\n " . $url . " \n";
            print_r($corpoRequisicao);
            return false;
         }
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            //CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $encodedData
         ));

         $resposta = curl_exec($curl);
         curl_close($curl);
         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo $resposta, "\n";
         }
         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);

            if (isset($resultado['erros']))
            {
               throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['error']))
            {
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else
         {
            throw new \Exception('Erro ao registrar boleto não foi possível conectar ao banco');
         }
      }
      catch (Exception $e)
      {
         throw new \Exception('Erro ao registrar boleto:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }

   /**
    * Monta o corpo da requisição no formato esperado pelo banco configurado.
    * Recebe o array já normalizado (padrão que hoje é usado para o BB)
    * e devolve o array no formato específico do banco.
    */
   private function montarCorpoRequisicao(array $dadosBoleto)
   {
      switch ($this->banco)
      {
         case '341': // Itaú
            return Itau::montarCorpo($dadosBoleto, $this->sandbox);

            // case '033': // futuramente Santander, etc.
            //     return $this->montarCorpoSantander($dadosBoleto);

         default:
            // Mantém o comportamento atual (formato BB) para os demais bancos
            return $dadosBoleto;
      }
   }


   /** Gera um GUID v4 (UUID) */
   private function gerarGuidV4()
   {
      $data = random_bytes(16);
      $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // versão 4
      $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // variante IETF
      return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
   }

   /**
    * Busca os dados de boletos bancários
    * @param array $busca  Dados para busca
    * @returns array|bool Objeto dados do(s) boleto(s)
    * @throws Exception Quando houver
    */
   public function getBoleto(array $dados)
   {
      try
      {

         $curl = $this->prepararCurl();
         $parametros = '?';

         $buscaIndividual = false;
         /*Criar variavel para normalizacao, nela indicar o banco e a forma, assim chamar a classe do determinado banco e normalizar igual ao do banco do brasil
          verificar como retorna a busca por vários boletos do banco do brasil para formalizar como padrão */
         switch ($this->banco)
         {
            case '001':
               $url = $this->getURL('cobranca') . '/boletos';
               $parametros = '?gw-dev-app-key=' . $this->appdevkey;
               if (isset($dados['id']))
               {
                  $url .= '/' . $dados['id'];
                  $buscaIndividual = true;
               }
               $campos = ['numeroConvenio', 'indicadorSituacao', 'agenciaBeneficiario', 'contaBeneficiario', 'dataInicioMovimento', 'dataFimMovimento', 'dataInicioRegistro', 'dataFimRegistro', 'codigoTipoTitulo', 'carteiraConvenio', 'variacaoCarteiraConvenio'];
               break;
            case '341':
               if (isset($dados['view']) && $dados['view'] === 'specific')
               {
                  $url = $this->getURL('cobrancadetalhe') . '/boletos';
                  $buscaIndividual = true;
               }
               else $url = $this->getURL('cobrancalista') . '/boletos';
               $campos = ['view', 'id_beneficiario', 'idBeneficiario', 'codigo_carteira', 'nosso_numero', 'seuNumero', 'situacao', 'dataEntrada', 'dataPagamento', 'dataVencimento', 'page', 'pagesize'];
               break;
            default:
               throw new \Exception('Banco não suportado para consulta de boleto');
         }
         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            var_dump($dados);
            print_r($campos);
         }
         foreach ($campos as $campo)
         {
            if (isset($dados[$campo]))
            {

               $parametros .= '&' . $campo . '=' . (is_array($dados[$campo]) ? implode('', $dados[$campo]) : $dados[$campo]);
            }
         }

         $url .= $parametros;
         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo $url, "\n";
         }
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'GET',
         ));

         $resposta = curl_exec($curl);
         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo $resposta, "\n";
         }
         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);
            if (isset($resultado['erros']))
            {
               throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['message']))
            {
               throw new \Exception($resultado['message'] . (isset($resultado['fields']) ? ' - ' . $resultado['fields'] : ''));
            }
            if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
            {
               print_r($resultado);
            }
            switch ($this->banco)
            {
               case '001':
                  if ($buscaIndividual) $resultado = Brasil::normalizarRetornoBoleto($resultado);
                  else $resultado = Brasil::normalizarListaBoletos($resultado);
                  break;
               case '341':
                  if ($buscaIndividual) $resultado = Itau::normalizarRetornoBoleto($resultado);
                  else $resultado = Itau::normalizarListaBoletos($resultado);
                  break;
            }

            return $resultado;
         }
         else
         {
            throw new \Exception('Erro ao consultar boleto - sem resposta');
         }
      }
      catch (Exception $e)
      {
         //\print_r(\Plotag\Enter8\Charset::utf8($e->getMessage()));
         throw new \Exception('Erro ao consultar boleto:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }

   /**
    * Busca os dados do determinado boleto
    * @param array $busca  Dados para busca
    * @param string $acao  Define a determinada ação para o boleto como (baixar)
    * @returns array|bool Objeto dados do(s) boleto(s)
    * @throws Exception Quando houver
    */
   public function alterarBoleto(array $dados, $acao = '')
   {
      try
      {
         if (!isset($dados['id'])) throw new \Exception('ID inválido');

         /*Definir a URL aqui para caso tenha ações poderá alterar a URL */
         $url = $this->getURL('cobranca') . '/boletos';
         $parametros = '';
         if ($this->banco == '001') $parametros = '?gw-dev-app-key=' . $this->appdevkey;
         $url .= '/' . $dados['id'];

         $novosCampos = array();
         $metodo = 'PATCH';
         if ($acao == '')
         {
            if ($this->banco == '001')
            {
               if (!isset($dados['numeroConvenio'])) throw new \Exception('Número do convênio inválido');
               $parametros .= '&numeroConvenio=' . $dados['numeroConvenio'];
            }
            $campoPossivel = [
               'indicadorCancelarAbatimento' => '',
               'indicadorAlterarDataDesconto' => '',
               'indicadorAlterarDesconto' => '',
               'indicadorAlterarEnderecoPagador' => '',
               'indicadorAlterarPrazoBoletoVencido' => '',
               'indicadorAlterarSeuNumero' => '',
               'indicadorAtribuirDesconto' => '',
               'indicadorCancelarProtesto' => '',
               'indicadorCobrarJuros' => '',
               'indicadorCobrarMulta' => '',
               'indicadorDispensarJuros' => '',
               'indicadorDispensarMulta' => '',
               'indicadorIncluirAbatimento' => '',
               'indicadorNegativar' => '',
               'indicadorNovaDataVencimento' => '',
               'indicadorProtestar' => '',
               'indicadorSustacaoProtesto' => '',
               'numeroConvenio' => '',
               'alteracaoData' => [
                  'novaDataVencimento' => ''
               ],
               'desconto' => [
                  'tipoPrimeiroDesconto' => '',
                  'valorPrimeiroDesconto' => '',
                  'percentualPrimeiroDesconto' => '',
                  'dataPrimeiroDesconto' => '',
                  'tipoSegundoDesconto' => '',
                  'valorSegundoDesconto' => '',
                  'percentualSegundoDesconto' => '',
                  'dataSegundoDesconto' => '',
                  'tipoTerceiroDesconto' => '',
                  'valorTerceiroDesconto' => '',
                  'percentualTerceiroDesconto' => '',
                  'dataTerceiroDesconto' => ''
               ],
               'alteracaoDesconto' => [
                  'tipoPrimeiroDesconto' => '',
                  'novoValorPrimeiroDesconto' => '',
                  'novoPercentualPrimeiroDesconto' => '',
                  'novaDataLimitePrimeiroDesconto' => '',
                  'tipoSegundoDesconto' => '',
                  'novoValorSegundoDesconto' => '',
                  'novoPercentualSegundoDesconto' => '',
                  'novaDataLimiteSegundoDesconto' => '',
                  'tipoTerceiroDesconto' => '',
                  'novoValorTerceiroDesconto' => '',
                  'novoPercentualTerceiroDesconto' => '',
                  'novaDataLimiteTerceiroDesconto' => ''
               ],
               'alteracaoDataDesconto' => [
                  'novaDataLimitePrimeiroDesconto' => '',
                  'novaDataLimiteSegundoDesconto' => '',
                  'novaDataLimiteTerceiroDesconto' => ''
               ],
               'protesto' => [
                  'quantidadeDiasProtesto' => ''
               ],
               'abatimento' => [
                  'valorAbatimento' => ''
               ],
               'alteracaoAbatimento' => [
                  'novoValorAbatimento' => ''
               ],
               'juros' => [
                  'tipoJuros' => '',
                  'valorJuros' => '',
                  'taxaJuros' => ''
               ],
               'multa' => [
                  'tipoMulta' => '',
                  'valorMulta' => '',
                  'dataInicioMulta' => '',
                  'taxaMulta' => ''
               ],
               'negativacao' => [
                  'quantidadeDiasNegativacao' => '',
                  'tipoNegativacao' => ''
               ],
               'alteracaoSeuNumero' => [
                  'codigoSeuNumero' => ''
               ],
               'alteracaoEndereco' => [
                  'enderecoPagador' => '',
                  'bairroPagador' => '',
                  'cidadePagador' => '',
                  'UFPagador' => '',
                  'CEPPagador' => ''
               ],
               'alteracaoPrazo' => [
                  'quantidadeDiasAceite' => ''
               ]
            ];

            foreach ($campoPossivel as $key => $item)
            {
               if (isset($dados[$key]))
               {
                  if (is_array($item))
                  {
                     $novosCampos[$key] = array();
                     foreach ($item as $subkey => $subitem)
                     {
                        if (isset($dados[$key][$subkey])) $novosCampos[$key][$subkey] = $dados[$key][$subkey];
                     }
                  }
                  else $novosCampos[$key] = $dados[$key];
               }
            }

            if (count($novosCampos) == 0)
            {
               throw new \Exception('Nenhum campo encontrado para alterar');
            }
         }
         else
         {
            switch ($acao)
            {
               case 'baixar':
                  if ($this->banco == '341')
                  {
                     $url .= '/baixa';
                     $novosCampos = new \stdClass();
                  }
                  else
                  {
                     $metodo = 'POST';
                     $url .= '/baixar';
                     $novosCampos['numeroConvenio'] = $dados['numeroConvenio'];
                  }
                  break;
               default:
                  throw new \Exception('Ação (' . $acao . ') não encontrada para alterar boleto');
            }
         }

         $curl = $this->prepararCurl();

         /*Adicionando os parametros na URL */
         $url .= $parametros;

         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $metodo,
         ));

         curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($novosCampos));

         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo $url, "\n";
            echo $metodo, "\n";
            print_r($novosCampos);
            var_dump(json_encode($novosCampos));
         }
         $resposta = curl_exec($curl);
         curl_close($curl);
         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo "resposta \n";
            echo $resposta, "\n";
         }

         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);
            if (isset($resultado['erros']))
            {
               throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['errors']))
            {
               throw new \Exception(var_export($resultado['errors'], true));
            }
            elseif (isset($resultado['error']))
            {
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else
         {
            /*Se for baixar e banco itau então o retorno é vazio mesmo  */
            if ($acao == 'baixar' && $this->banco == '341') return true;
            throw new \Exception('Retorno vazio');
         }
      }
      catch (Exception $e)
      {
         throw new \Exception('Erro ao alterar boleto:' . $e->getMessage() . $url);
      }
   }

   /**
    * Regitra o determinado PIX
    * @param array $dados  Dados do para o PIX
    * @returns array|bool Objeto, caso o registro foi recebido com êxito retorna os dados, ou false, caso contrário
    * @throws Exception Quando houver
    */
   public function registrarPIX(array $dados)
   {

      try
      {
         $campoPossivel = array('txid', 'calendario' => array('expiracao', 'criacao'), 'devedor' => array('cnpj', 'cpf', 'nome'), 'valor' => array('original', 'modalidadeAlteracao'), 'infoAdicionais' => [], 'chave', 'solicitacaoPagador', 'infoPagador');

         $dadosPIX = array();
         foreach ($campoPossivel as $key => $nome)
         {
            if (is_array($nome))
            {
               if (!isset($dados[$key]) || !is_array($dados[$key])) continue;

               $dadosPIX[$key] = array();
               if (empty($nome))
               {
                  if (is_array($dados[$key]))
                  {
                     foreach ($dados[$key] as $item)
                     {
                        if (is_array($item))
                        {
                           // Opcional: filtrar apenas os campos permitidos
                           $itemFiltrado = [];
                           foreach (['nome', 'valor'] as $campoPermitido)
                           {
                              if (isset($item[$campoPermitido]))
                              {
                                 $itemFiltrado[$campoPermitido] = $item[$campoPermitido];
                              }
                           }
                           $dadosPIX[$key][] = $itemFiltrado;
                        }
                     }
                  }
               }
               else
               {
                  foreach ($nome as $nomeinterno)
                  {
                     if (isset($dados[$key][$nomeinterno])) $dadosPIX[$key][$nomeinterno] = $dados[$key][$nomeinterno];
                  }
               }
            }
            elseif (isset($dados[$nome])) $dadosPIX[$nome] = $dados[$nome];
         }

         if (!isset($dadosPIX['calendario'])) $dadosPIX['calendario'] = array();
         //if ( !isset($dadosPIX['calendario']['criacao'])) $dadosPIX['calendario']['criacao'] = date("Y-m-d\TH:i:sP");
         if (!isset($dadosPIX['calendario']['expiracao'])) $dadosPIX['calendario']['expiracao'] = 3600;

         $curl = $this->prepararCurl();

         $encodedData = json_encode($dadosPIX);
         if ($encodedData === false)
         {
            if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
            {
               print_r($dadosPIX);
            }
            throw new \Exception('Erro na conversão dos dados para enviar ao banco');
         }

         $url = $this->getURL('pix') . '/cob';
         /*Se tiver TXTID então adicionar na URL */
         if (isset($dadosPIX['txid'])) $url .= '/' . $dados['txid'];
         if ($this->appdevkey != '') $url .= '?gw-dev-app-key=' . $this->appdevkey;

         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            //CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_CUSTOMREQUEST => 'PUT',
            //CURLOPT_CUSTOMREQUEST => 'PATCH',
            CURLOPT_POSTFIELDS => $encodedData
         ));

         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo "aquiiii dadosPIX \n" . $url;
            print_r($dadosPIX);
         }
         $resposta = curl_exec($curl);

         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            var_dump($resposta);
         }
         curl_close($curl);

         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);
            if (isset($resultado['erros']))
            {
               throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['error']))
            {
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else
         {
            $resultado = '<span class="formok">Não foi possível conectar ao banco:</span>';
            $resultado .= curl_errno($curl) . ' - ';
            $resultado .= curl_error($curl) . ' - ';
            $resultado .= curl_getinfo($curl, CURLINFO_HTTP_CODE);
            throw new \Exception($resultado);
         }
      }
      catch (Exception $e)
      {
         throw new \Exception('Erro ao registrar PIX:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }

   /**
    * Busca os dados do determinado PIX
    * @param array $busca  Dados para busca
    * @returns array|bool Objeto dados do(s) PIX(s)
    * @throws Exception Quando houver
    */
   public function getPIX(array $dados)
   {
      try
      {

         $curl = $this->prepararCurl();

         $url = $this->getURL('pix');
         $parametros = '?gw-dev-app-key=' . $this->appdevkey;

         $url .= '/cob/';
         if (isset($dados['txid'])) $url .= $dados['txid'];

         $url .= $parametros;
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'GET',
         ));

         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo "getPIX \n";
            echo $url, "\n";
         }
         $resposta = curl_exec($curl);
         curl_close($curl);

         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);
            if (isset($resultado['erros']))
            {
               throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['error']))
            {
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else
         {
            throw new \Exception('Erro ao consultar PIX - sem resposta');
         }
      }
      catch (Exception $e)
      {
         //\print_r(\Plotag\Enter8\Charset::utf8($e->getMessage()));
         throw new \Exception('Erro ao consultar PIX:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }

   /**
    * Busca os dados dos PIXs
    * @param array $busca  Dados para busca
    * @returns array|bool Objeto dados do(s) PIX(s)
    * @throws Exception Quando houver
    */
   public function buscaPIX(array $dados)
   {
      try
      {

         $verbose = fopen('php://temp', 'w+');

         $curl = $this->prepararCurl();

         $url = $this->getURL('pix');
         $parametros = '/pix?gw-dev-app-key=' . $this->appdevkey;

         if (isset($dados['inicio'])) $parametros .= '&inicio=' . $dados['inicio'];
         if (isset($dados['fim'])) $parametros .= '&fim=' . $dados['fim'];
         if (isset($dados['cnpj'])) $parametros .= '&cnpj=' . $dados['cnpj'];
         elseif (isset($dados['cnpj'])) $parametros .= '&cpf=' . $dados['cpf'];

         if (isset($dados['paginacao']))
         {
            if (isset($dados['paginacao']['paginaAtual']) && \is_numeric($dados['paginacao']['paginaAtual'])) $parametros .= '&paginaAtual=' . $dados['paginacao']['paginaAtual'];
         }

         $url .= $parametros;

         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'GET',
         ));
         if ((int)$_SESSION['idusuario'] === 1 && isset($_SESSION['debug']) && (int)$_SESSION['debug'] === 1)
         {
            echo "buscaPIX \n";
            echo $url, "\n";
         }
         $resposta = curl_exec($curl);

         /*
         $info = curl_getinfo($curl);
         // Process or display the $sentHeaders as needed
         echo "aquiiii headers \n";
         print_r($info);
         */

         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);

            if (isset($resultado['erros']))
            {
               if (isset($resultado['erros'][0]) && isset($resultado['erros'][0]['codigo'])) throw new \Exception($resultado['erros'][0]['codigo'] . ':' . $resultado['erros'][0]['mensagem']);
               else throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['error']))
            {
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else
         {
            throw new \Exception('Erro ao buscar PIX - sem resposta');
         }
      }
      catch (Exception $e)
      {
         throw new \Exception('Retorno busca PIX:<p>' . $e->getMessage() . '</p>');
      }
   }
   /**
    * Altera o determinado PIX
    * @param array $dados  Dados do para o PIX
    * @returns array|bool Objeto, caso o registro foi recebido com êxito retorna os dados, ou false, caso contrário
    * @throws Exception Quando houver
    */
   public function alterarPIX(array $dados)
   {
      try
      {
         $campoPossivel = array('txid', 'calendario' => array('expiracao', 'criacao'), 'devedor' => array('cnpj', 'cpf', 'nome'), 'valor' => array('original', 'modalidadeAlteracao'), 'chave', 'solicitacaoPagador', 'status', 'infoAdicionais' => array('nome', 'valor'));

         $dadosPIX = array();
         foreach ($campoPossivel as $key => $nome)
         {
            if (is_array($nome))
            {
               if (!isset($dados[$key]) || !is_array($dados[$key])) continue;
               $dadosPIX[$key] = array();

               foreach ($nome as $nomeinterno)
               {
                  if (isset($dados[$key][$nomeinterno])) $dadosPIX[$key][$nomeinterno] = $dados[$key][$nomeinterno];
               }
            }
            elseif (isset($dados[$nome])) $dadosPIX[$nome] = $dados[$nome];
         }

         $curl = $this->prepararCurl();

         $encodedData = json_encode($dadosPIX);

         $url = $this->getURL('pix') . '/cob';
         /*Se tiver TXTID então adicionar na URL */
         if (!isset($dadosPIX['txid'])) throw new \Exception('Erro ao alterar PIX chave inválida');

         $url .= '/' . $dados['txid'];
         $url .= '?gw-dev-app-key=' . $this->appdevkey;

         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'PATCH',
            CURLOPT_POSTFIELDS => $encodedData
         ));

         $resposta = curl_exec($curl);
         curl_close($curl);

         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);
            if (isset($resultado['erros']))
            {
               throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['error']))
            {
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else
         {
            throw new \Exception('Erro ao alterar PIX não foi possível conectar ao banco');
         }
      }
      catch (Exception $e)
      {
         throw new \Exception('Erro ao alterar PIX:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }
   /**
    * Realiza o pagamento do determinado PIX
    * @param array $dados  Dados do para o PIX
    * @returns array|bool Objeto, caso o registro foi recebido com êxito retorna os dados, ou false, caso contrário
    * @throws Exception Quando houver
    */
   public function pagarPIX(array $dados)
   {
      if ($this->banco == '001') $url = 'https://api.hm.bb.com.br/testes-portal-desenvolvedor/v1/boletos-pix/pagar?gw-app-key=95cad3f03fd9013a9d15005056825665';
      else throw new \Exception('Banco (' . $this->banco . ') sem função para pagar PIX');

      try
      {
         $curl = $this->prepararCurl();

         $encodedData = json_encode(array('pix' => $dados['textoqrcode']));
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $encodedData
         ));

         $resposta = curl_exec($curl);
         curl_close($curl);
         \var_dump($resposta);

         if ($resposta)
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta, true);
            if (isset($resultado['erros']))
            {
               throw new \Exception(var_export($resultado['erros'], true));
            }
            elseif (isset($resultado['error']))
            {
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else
         {
            throw new \Exception('Erro ao pagar PIX não foi possível conectar ao banco');
         }
      }
      catch (Exception $e)
      {
         throw new \Exception('Erro ao pagar PIX:' . \Plotag\Enter8\Charset::utf8($e->getMessage()));
      }
   }
   /**
    * Detecta o tipo de certificado (P12 ou PEM) com base na extensão do arquivo ou no conteúdo do arquivo.
    * @param string $caminhoCertificado Caminho para o arquivo de certificado
    * @returns string Tipo de certificado ('P12' ou 'PEM')
    */
   private function detectarTipoCertificado($caminhoCertificado)
   {
      $extensao = strtolower(pathinfo($caminhoCertificado, PATHINFO_EXTENSION));

      // 1ª tentativa: pela extensão do arquivo
      if (in_array($extensao, ['pfx', 'p12']))
      {
         return 'P12';
      }

      if (in_array($extensao, ['crt', 'pem', 'cer']))
      {
         return 'PEM';
      }

      // 2ª tentativa: pelo conteúdo do arquivo, caso a extensão não seja confiável
      $conteudo = @file_get_contents($caminhoCertificado);

      if ($conteudo === false)
      {
         throw new Exception("Não foi possível ler o arquivo de certificado: {$caminhoCertificado}");
      }

      if (strpos($conteudo, '-----BEGIN CERTIFICATE-----') !== false)
      {
         return 'PEM';
      }

      // Se não é texto PEM legível, assume-se binário -> P12
      return 'P12';
   }
}
