<?php
namespace Plotag\Enter8;

use Exception;

/**
 *  Class responsible for communication with Branco do Brasil WebServices
 *
 * @category  library
 * @package   BoletoWebService
 * @license   https://opensource.org/licenses/MIT MIT
 * @author    Reginaldo Coimbra Vieira < recovieira@gmail.com >
 * @link      https://github.com/recovieira/bbboletowebservice.git for the canonical source repository
 */


class OpenBanking {

	private $banco;
	private $appdevkey;
	private $clientid;
	private $clientsecret;
	private $certificado;
	private $chaveprivada;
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
      if ( isset($params['banco']) ) {
         if ( self::getBanco($params['banco'])===false ){
            throw new \Exception('Não possui suporte para o banco ('.$params['banco'].') ');
         }

         $this->banco = $params['banco'];
      }
      if ( isset($params['clientid']) ) $this->clientid = trim($params['clientid']);
      if ( isset($params['clientsecret']) ) $this->clientsecret = trim($params['clientsecret']);
      if ( isset($params['certificado']) ) $this->certificado = trim($params['certificado']);
      if ( isset($params['chaveprivada']) ) $this->chaveprivada = trim($params['chaveprivada']);
      if ( isset($params['sandbox']) && (\is_bool($params['sandbox']) || (int)$params['sandbox']===1)) $this->sandbox = $params['sandbox'];
      if ( isset($params['appdevkey']) ) $this->appdevkey = $params['appdevkey'];
      if ( isset($params['tiporequisicao']) ) $this->tiporequisicao = $params['tiporequisicao'];
	}

	/**
  	 * Retorna ou confirma se o banco está disponível
  	 *
  	 * @param String $codigobanco='' Código do banco para confirmar se eleestá disponível
  	 * @returns array|bool lista dos bancos disponíveis
  	 */
	public static function getBanco(String $codigobanco='')
	{
      $listaBanco = array('001'=>'001 - Banco do Brasil','341'=>'341 - Banco Itaú S.A.');
      if ( $codigobanco!='' && isset($listaBanco[$codigobanco]) ) return isset($listaBanco[$codigobanco]);
      elseif ( $codigobanco!='' ) return false;
      else return $listaBanco;
	}

	/**
	 * Inicia as configurações do Curl útil para
	 * realizar as requisições de token e registro de boleto
    * @param bollean $autorizacao Se for para preparar o CURL para solicitar token
	 * @returns resource Curl pré-configurado
    * @throws Exception Quando houver
	 */
	private function prepararCurl($autorizacao=false)
	{
      $escopo = '';
      /*Se for solicitar token exibir escopo */
      if ( $autorizacao!==false && $this->tiporequisicao=='' ){
         throw new \Exception('Escopo não configurado para preparar CURL ');
      }
      elseif ( $autorizacao!==false ){
         switch($this->tiporequisicao){
            case 'cob.write':$escopo = 'cob.write';
               break;
            case 'cob.read':$escopo = 'cob.read';
               break;
            case 'pix.write':$escopo = 'pix.write';
               break;
            case 'pix.read':$escopo = 'pix.read';
               break;
            case 'cobrancas.requisicao':$escopo = 'cobrancas.boletos-requisicao';
               break;
            case 'cobrancas.info':
            default:$escopo = 'cobrancas.boletos-info';
         }
      }

      try{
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

         if ( $autorizacao===false ){
            curl_setopt_array($curl, array(
               CURLOPT_HTTPHEADER =>  array(
                  'Authorization: Bearer '.$this->obterToken(false),
                  'Content-Type: application/json'
               )
            ));
         }
         else {
            switch($this->banco)
            {
               case '001': $httpheader = array('Authorization: Basic ' . base64_encode($this->clientid . ':' . $this->clientsecret),'Cache-Control: no-cache');
                           $postfields = 'grant_type=client_credentials'.($escopo!=''?'&scope='.$escopo:'');
                  break;
               case '341': $httpheader = array('Content-Type:application/x-www-form-urlencoded');
                     $postfields = http_build_query(array('grant_type'=>'client_credentials','client_id'=>$this->clientid,'client_secret'=>$this->clientsecret));
                     curl_setopt($curl, CURLOPT_SSLCERT, $this->certificado);
                     curl_setopt($curl, CURLOPT_SSLKEY, $this->chaveprivada);
                  break;
            }

            curl_setopt_array($curl, array(
               CURLOPT_URL => $this->getURL('auth'),
               CURLOPT_POSTFIELDS => $postfields,
               CURLOPT_HTTPHEADER => $httpheader
            ));
         }

         if ( (int)$_SESSION['idusuario']===1 && isset($_SESSION['debug']) && (int)$_SESSION['debug']===1 )
         {
            echo $this->getURL('auth'),"\n";
            echo $this->clientid,"\n";
            echo $this->clientsecret,"\n";
         }
         return $curl;
      }catch(Exception $e){
         throw new \Exception('Erro ao iniciar CURL:'.$e->getMessage());
      }
	}

	/**
	 * Retorna a determinada URL
    * @param String $tipourl Se é autorização(auth), cobranca, pix
	 * @returns boll Curl pré-configurado
    * @throws Exception Quando dados inválidos poara URL
	 */
	private function getURL($tipourl=false)
	{
      switch($this->banco)
      {
         case '001':if ($tipourl=='auth') return $this->sandbox ? 'https://oauth.sandbox.bb.com.br/oauth/token':'https://oauth.bb.com.br/oauth/token';
               elseif ($tipourl=='cobranca') return $this->sandbox ? 'https://api.hm.bb.com.br/cobrancas/v2':'https://api.bb.com.br/cobrancas/v2';
                  else return $this->sandbox ? 'https://api.hm.bb.com.br/pix/v2':'https://api.bb.com.br/pix/v2';
            break;
         case '341':if ($tipourl=='auth') return 'https://sts.itau.com.br/api/oauth/token';
               elseif ($tipourl=='cobranca') return 'https://api.itau.com.br/cash_management/v2/boletos';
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
      try{
			if ($this->tokenEmCache && !$naousarcache) return $this->tokenEmCache;

         $curl = $this->prepararCurl(true);

         $resposta = curl_exec($curl);

         curl_close($curl);

			// Recebe os dados do WebService no formato JSON.
			// Realiza o parse da resposta e retorna.
			// Caso seja um valor vazio ou fora do formato, retorna false.
			$resultado = json_decode($resposta);
         if ( (int)$_SESSION['idusuario']===1 && isset($_SESSION['debug']) && (int)$_SESSION['debug']===1 )
         {
            \var_dump($resultado);
         }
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
               throw new \Exception($resultado->error.' => '.$resultado->error_description);
            }
			}

         return false;
      }catch(Exception $e){
         throw new \Exception('Erro ao obter token:'.$e->getMessage());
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
      try{
         $campoPossivel = array('numeroConvenio','numeroCarteira','numeroVariacaoCarteira','codigoModalidade','dataEmissao','dataVencimento','valorOriginal','valorAbatimento','quantidadeDiasProtesto','quantidadeDiasNegativacao','orgaoNegativador',
            'indicadorAceiteTituloVencido','numeroDiasLimiteRecebimento','codigoAceite','codigoTipoTitulo','descricaoTipoTitulo','indicadorPermissaoRecebimentoParcial','numeroTituloBeneficiario','campoUtilizacaoBeneficiario','numeroTituloCliente',
            'mensagemBloquetoOcorrencia','desconto'=>array('tipo','dataExpiracao','porcentagem','valor'),'segundoDesconto'=>array('tipo','dataExpiracao','porcentagem','valor'),'terceiroDesconto'=>array('tipo','dataExpiracao','porcentagem','valor'),
            'jurosMora'=>array('tipo','porcentagem','valor'),'multa'=>array('tipo','data','porcentagem','valor'),'pagador'=>array('tipoInscricao','numeroInscricao','nome','endereco','cep','cidade','bairro','uf','telefone'),
            'beneficiarioFinal'=>array('tipoInscricao','numeroInscricao','nome'),'indicadorPix');


         $dadosBoleto = array();
         foreach($campoPossivel as $key=>$nome)
         {
            if ( is_array($nome) )
            {
               if ( !isset($dados[$key]) || !is_array($dados[$key]) ) continue;
               $dadosBoleto[$key] = array();

               foreach($nome as $nomeinterno)
               {
                  if ( isset($dados[$key][$nomeinterno]) ) $dadosBoleto[$key][$nomeinterno] = $dados[$key][$nomeinterno];
               }
            }
            elseif ( isset($dados[$nome]) ) $dadosBoleto[$nome] = $dados[$nome];
         }

         /*Se for itau corrigindo valores */
         if ( $this->banco=='341' )
         {
            //$campoPossivelItau = array(
               //'etapa_processo_boleto' => 'validacao',
               //'codigo_canal_operacao' => 'API',
               //'beneficiario' => array('id_beneficiario' => '006400506348'),
            //   'dado_boleto' => array(
                  //'descricao_instrumento_cobranca' => 'boleto',
                  //'tipo_boleto' => 'a vista',
                  //'codigo_carteira' => '109',
                  //'valor_total_titulo' => '00000000000010000',
                  //'codigo_especie' => '01',
                  //'valor_abatimento' => '000',
                  //'data_emissao' => '2023-06-22',
                  //'indicador_pagamento_parcial' => true,
                  /*'quantidade_maximo_parcial' => 0,
                  'pagador' => array(
                     'pessoa' => array('nome_pessoa' => 'Guilherme Filho','tipo_pessoa' => array('codigo_tipo_pessoa' => 'F','numero_cadastro_pessoa_fisica' => '31157983855')),
                     'endereco' => array('nome_logradouro' => 'Rua endereço,71','nome_bairro' => 'Bras','nome_cidade' => 'Sao Paulo','sigla_UF' => 'SP','numero_CEP' => '03019000')
                  ),
                  'dados_individuais_boleto' => array(
                     array('numero_nosso_numero' => '20000002','data_vencimento' => '2023-07-24','valor_titulo' => '00000000000010000','texto_uso_beneficiario' => '2','texto_seu_numero' => '2')
                  ),
                  'multa' => array('codigo_tipo_multa' => '02','quantidade_dias_multa' => 1,'percentual_multa' => '000000100000'),
                  'juros' => array('codigo_tipo_juros' => 90,'quantidade_dias_juros' => 1,'percentual_juros' => '000000100000'),
                  'recebimento_divergente' => array('codigo_tipo_autorizacao' => '01'),
                  'instrucao_cobranca' => array(array('codigo_instrucao_cobranca' => '1','quantidade_dias_apos_vencimento' => 2,'dia_util' => false)
                  ),
                  'desconto_expresso' => false));*/

            $novoDadoBoleto = array('etapa_processo_boleto' => 'validacao','codigo_canal_operacao' => 'API','dado_boleto' => array('descricao_instrumento_cobranca' => 'boleto','tipo_boleto' => 'a vista','indicador_pagamento_parcial'=>false));
            $novoDadoBoleto['beneficiario'] = array('id_beneficiario'=>isset($dadosBoleto['id_beneficiario'])?$dadosBoleto['id_beneficiario']:'');
            $novoDadoBoleto['dado_boleto']['codigo_carteira'] = $dadosBoleto['numeroCarteira'];
            $novoDadoBoleto['dado_boleto']['valor_total_titulo'] = $dadosBoleto['valorOriginal'];
            /*  1- CHEQUE,2- DUPLICATA MERCANTIL,3- DUPLICATA MTIL POR INDICACAO,4- DUPLICATA DE SERVICO,5- DUPLICATA DE SRVC P/INDICACAO,6- DUPLICATA RURAL,7- LETRA DE CAMBIO,8- NOTA DE CREDITO COMERCIAL,9- NOTA DE CREDITO A EXPORTACAO,
               10- NOTA DE CREDITO INDULTRIAL,11- NOTA DE CREDITO RURAL,12- NOTA PROMISSORIA,13- NOTA PROMISSORIA RURAL,14- TRIPLICATA MERCANTIL,15- TRIPLICATA DE SERVICO,16- NOTA DE SEGURO,17- RECIBO,18- FATURA,19- NOTA DE DEBITO,
               20- APOLICE DE SEGURO,21- MENSALIDADE ESCOLAR,22- PARCELA DE CONSORCIO,23- DIVIDA ATIVA DA UNIAO,24- DIVIDA ATIVA DE ESTADO,25- DIVIDA ATIVA DE MUNICIPIO,31- CARTAO DE CREDITO,32- BOLETO PROPOSTA,33- BOLETO APORTE,99- OUTROS.*/
            /*,1=>DM=>Duplicata de Venda Mercantil,2=>NP=>Nota Promissória,3=>NS=>Nota de Seguro,4=>ME=>Mensalidade Escolar,5=>RC=>Recibo,6=>CT=>Contrato,8=>DS=>Duplicata de Prestação de Serviços Original,9=>LC=>Letra de Câmbio,
               15=>DD=>Documento de Dívida,16=>EC=>Encargos Condominais,17=>FS=>Fatura de Serviço,18=>BDP=>Boleto Proposta,33=>BDA=>Boleto Depósito Aporte (procure seu gerente para uso dessa espécie),88=>CBI=>Cédula de Crédito Bancário por Indicação,
               89=>CC=>Contrato de Câmbio,90=>CCB=>Cédula de Crédito Bancário,91=>CD=>Confissão de Dívida,92=>CH=>Cheque,93=>CM=>Contrato de Mútuo,94=>CPS=>Conta de Prestação de Serviços,95=>DMI=>Duplicata de Venda Mercantil por Indicação,
               96=>DSI=>Duplicata de Prestação de Serviços - Original Por Indicação,97=>RA=>Recibo de Aluguel (PJ),98=>TA=>Termo de acordo,99=>DV=>Diversos*/
            if ( (int)$dadosBoleto['codigoTipoTitulo']===2 ) $novoDadoBoleto['dado_boleto']['codigo_especie'] = 1;
            elseif ( (int)$dadosBoleto['codigoTipoTitulo']===4 ) $novoDadoBoleto['dado_boleto']['codigo_especie'] = 8;

            if ( isset($dadosBoleto['valorAbatimento']) ) $novoDadoBoleto['dado_boleto']['valor_abatimento'] = $dadosBoleto['valorAbatimento'];
            if ( isset($dadosBoleto['data_emissao']) ) $novoDadoBoleto['dado_boleto']['valor_abatimento'] = $dadosBoleto['dataEmissao'];

            $novoDadoBoleto['dado_boleto']['pagador'] = array('pessoa'=>array(),'endereco'=>array());




         }

         $curl = $this->prepararCurl();

         $encodedData = json_encode($dadosBoleto);
         //echo 'A'.$encodedData,"\n";
         $url = $this->getURL('cobranca');
         $url = $this->getURL('cobranca').'/boletos';
         $url = $this->getURL('cobranca').'/?gw-dev-app-key='.$this->appdevkey;
         $url = $this->getURL('cobranca').'/boletos?gw-dev-app-key='.$this->appdevkey.'&indicadorSituacao=A&agenciaBeneficiario=452&contaBeneficiario=123873&codigoEstadoTituloCobranca&dataInicioVencimento=14.09.2021&dataFimVencimento=14.09.2021';
         $url = $this->getURL('cobranca').'/boletos/00031285570000003051/?gw-dev-app-key='.$this->appdevkey.'';


         $url = $this->getURL('cobranca').'/boletos?gw-dev-app-key='.$this->appdevkey;

         //echo 'URL',"\n",$teste,"\n";
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            //CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $encodedData
         ));

			$resposta = curl_exec($curl);
			curl_close($curl);

         if ( $resposta )
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);
            if ( isset($resultado['erros']) ){
               throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Erro ao registrar boleto não foi possível conectar ao banco');
         }

      }catch(Exception $e){
         throw new \Exception('Erro ao registrar boleto:'.$e->getMessage());
      }
   }

	/**
  	 * Busca os dados de boletos bancários
  	 * @param array $busca  Dados para busca
  	 * @returns array|bool Objeto dados do(s) boleto(s)
    * @throws Exception Quando houver
  	 */
   public function getBoleto(array $dados)
   {
      try{

         $curl = $this->prepararCurl();

         $url = $this->getURL('cobranca').'/boletos';
         $parametros = '?';

         switch($this->banco)
         {
            case '001': $parametros = '?gw-dev-app-key='.$this->appdevkey;
               if ( isset($dados['id']) ) $url .= '/'.$dados['id'];
               $campos = ['numeroConvenio', 'indicadorSituacao', 'agenciaBeneficiario', 'contaBeneficiario', 'dataInicioMovimento', 'dataFimMovimento', 'dataInicioRegistro', 'dataFimRegistro', 'codigoTipoTitulo', 'carteiraConvenio', 'variacaoCarteiraConvenio'];
               break;
            case '341':$campos = ['id_beneficiario', 'codigo_carteira', 'nosso_numero'];
               break;
         }
         foreach ($campos as $campo) {
            if (isset($dados[$campo])) {
               $parametros .= '&' . $campo . '=' . $dados[$campo];
            }
         }

         $url .= $parametros;

         if ( (int)$_SESSION['idusuario']===1 && isset($_SESSION['debug']) && (int)$_SESSION['debug']===1 )
         {
            echo $url."\n";
         }
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'GET',
         ));

			$resposta = curl_exec($curl);

			curl_close($curl);

         if ( $resposta )
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);
            if ( isset($resultado['erros']) ){
               throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Erro ao consultar boleto - sem resposta');
         }

      }catch(Exception $e){
         //\print_r($e->getMessage());
         throw new \Exception('Erro ao consultar boleto:'.$e->getMessage());
      }
   }

	/**
  	 * Busca os dados do determinado boleto
  	 * @param array $busca  Dados para busca
  	 * @param string $acao  Define a determinada ação para o boleto como (baixar)
  	 * @returns array|bool Objeto dados do(s) boleto(s)
    * @throws Exception Quando houver
  	 */
   public function alterarBoleto(array $dados,$acao='')
   {
      try{
         if ( !isset($dados['id']) ) throw new \Exception('ID inválido');
         if ( !isset($dados['numeroConvenio']) ) throw new \Exception('Número do convênio inválido');

         /*Definir a URL aqui para caso tenha ações poderá alterar a URL */
         $url = $this->getURL('cobranca').'/boletos';
         $parametros = '?gw-dev-app-key='.$this->appdevkey;
         $url .= '/'.$dados['id'];

         $novosCampos = array();
         if ( $acao=='' ){
            $parametros .= '&numeroConvenio='.$dados['numeroConvenio'];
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

            foreach($campoPossivel as $key=>$item){
               if ( isset($dados[$key]) ){
                  if ( is_array($item) ){
                     $novosCampos[$key] = array();
                     foreach($item as $subkey=>$subitem){
                        if ( isset($dados[$key][$subkey]) ) $novosCampos[$key][$subkey] = $dados[$key][$subkey];
                     }
                  }
                  else $novosCampos[$key] = $dados[$key];
               }
            }

            if ( count($novosCampos)==0 ){
               throw new \Exception('Nenhum campo encontrado para alterar');
            }

            $metodo = 'PATCH';
         }
         else{
            switch($acao){
               case 'baixar': $url .= '/baixar';
                  $novosCampos['numeroConvenio'] = $dados['numeroConvenio'];
                  break;
               default: throw new \Exception('Ação ('.$acao.') não encontrada para alterar boleto');
            }
            $metodo = 'POST';
         }

         $curl = $this->prepararCurl();

         /*Adicionando os parametros na URL */
         $url .= $parametros;

         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $metodo,
         ));

         curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($novosCampos));

			$resposta = curl_exec($curl);
			curl_close($curl);

         if ( $resposta ){
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);
            if ( isset($resultado['erros']) ){
               throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['errors']) ){
               throw new \Exception(var_export($resultado['errors'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Erro ao alterar boleto');
         }
      }catch(Exception $e){
         throw new \Exception('Erro ao alterar boleto:'.$e->getMessage().$url);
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

      try{
         $campoPossivel = array('txid','calendario'=>array('expiracao','criacao'),'devedor'=>array('cnpj','cpf','nome'),'valor'=>array('original','modalidadeAlteracao'),'chave','solicitacaoPagador','infoAdicionais'=>array('nome','valor'));

         $dadosPIX = array();
         foreach($campoPossivel as $key=>$nome)
         {
            if ( is_array($nome) )
            {
               if ( !isset($dados[$key]) || !is_array($dados[$key]) ) continue;
               $dadosPIX[$key] = array();

               foreach($nome as $nomeinterno)
               {
                  if ( isset($dados[$key][$nomeinterno]) ) $dadosPIX[$key][$nomeinterno] = $dados[$key][$nomeinterno];
               }
            }
            elseif ( isset($dados[$nome]) ) $dadosPIX[$nome] = $dados[$nome];
         }

         if ( !isset($dadosPIX['calendario'])) $dadosPIX['calendario'] = array();
         //if ( !isset($dadosPIX['calendario']['criacao'])) $dadosPIX['calendario']['criacao'] = date("Y-m-d\TH:i:sP");
         if ( !isset($dadosPIX['calendario']['expiracao'])) $dadosPIX['calendario']['expiracao'] = 3600;

         $curl = $this->prepararCurl();

         $encodedData = json_encode($dadosPIX);
         if ( $encodedData===false )
         {
            if ( (int)$_SESSION['idusuario']===1 && isset($_SESSION['debug']) && (int)$_SESSION['debug']===1 )
            {
               print_r($dadosPIX);
            }
            throw new \Exception('Erro na conversão dos dados para enviar ao banco');
         }

         $url = $this->getURL('pix').'/cobqrcode';
         /*Se tiver TXTID então adicionar na URL */
         if ( isset($dadosPIX['txid']) ) $url .= '/'.$dados['txid'];
         $url .= '?gw-dev-app-key='.$this->appdevkey;

         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            //CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_CUSTOMREQUEST => 'PUT',
            //CURLOPT_CUSTOMREQUEST => 'PATCH',
            CURLOPT_POSTFIELDS => $encodedData
         ));

         $resposta = curl_exec($curl);

			curl_close($curl);

         if ( $resposta )
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);
            if ( isset($resultado['erros']) ){
               throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Não foi possível conectar ao banco');
         }

      }catch(Exception $e){
         throw new \Exception('Erro ao registrar PIX:'.$e->getMessage());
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
      try{

         $curl = $this->prepararCurl();

         $url = $this->getURL('pix');
         $parametros = '?gw-dev-app-key='.$this->appdevkey;

         $url .= '/cob/';
         if ( isset($dados['txid']) ) $url .= $dados['txid'];

         $url .= $parametros;
         //echo $url,"\n";
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'GET',
         ));

         $resposta = curl_exec($curl);
         curl_close($curl);

         if ( $_SESSION['idusuario']=='1' ){
            ///var_dump('echo');
            //var_dump($resposta);
         }
         if ( $resposta )
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);
            if ( isset($resultado['erros']) ){
               throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Erro ao consultar PIX - sem resposta');
         }

      }catch(Exception $e){
         //\print_r($e->getMessage());
         throw new \Exception('Erro ao consultar PIX:'.$e->getMessage());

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
      try{

         $curl = $this->prepararCurl();

         $url = $this->getURL('pix');
         $parametros = '?gw-dev-app-key='.$this->appdevkey;

         if ( isset($dados['inicio']) ) $parametros .= '&inicio='.$dados['inicio'];
         if ( isset($dados['fim']) ) $parametros .= '&fim='.$dados['fim'];
         if ( isset($dados['cnpj']) ) $parametros .= '&cnpj='.$dados['cnpj'];
         elseif ( isset($dados['cnpj']) ) $parametros .= '&cpf='.$dados['cpf'];

         if ( isset($dados['paginacao']) )
         {
            if ( isset($dados['paginacao']['paginaAtual']) && \is_numeric($dados['paginacao']['paginaAtual']) ) $parametros .= '&paginaAtual='.$dados['paginacao']['paginaAtual'];
         }

         $url .= $parametros;
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'GET',
         ));

         $resposta = curl_exec($curl);
         curl_close($curl);

         if ( $resposta )
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);

            if ( (int)$_SESSION['idusuario']===1 && isset($_SESSION['debug']) && (int)$_SESSION['debug']===1 )
            {
               echo "\n",$url,"\n";
               \var_dump($resultado);
               print_r($resultado);
            }
            if ( isset($resultado['erros']) ){
               if ( isset($resultado['erros'][0]) && isset($resultado['erros'][0]['codigo']) ) throw new \Exception($resultado['erros'][0]['codigo'].':'.$resultado['erros'][0]['mensagem']);
               else throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Erro ao buscar PIX - sem resposta');
         }

      }catch(Exception $e){
         if ( (int)$_SESSION['idusuario']===1 && isset($_SESSION['debug']) && (int)$_SESSION['debug']===1 )
         {
            echo "\n",$url,"\n";
            \var_dump($resposta);
            \var_dump($e->getMessage());
         }
         throw new \Exception('Retorno busca PIX:<p>'.$e->getMessage().'</p>');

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
      try{
         $campoPossivel = array('txid','calendario'=>array('expiracao','criacao'),'devedor'=>array('cnpj','cpf','nome'),'valor'=>array('original','modalidadeAlteracao'),'chave','solicitacaoPagador','status','infoAdicionais'=>array('nome','valor'));

         $dadosPIX = array();
         foreach($campoPossivel as $key=>$nome)
         {
            if ( is_array($nome) )
            {
               if ( !isset($dados[$key]) || !is_array($dados[$key]) ) continue;
               $dadosPIX[$key] = array();

               foreach($nome as $nomeinterno)
               {
                  if ( isset($dados[$key][$nomeinterno]) ) $dadosPIX[$key][$nomeinterno] = $dados[$key][$nomeinterno];
               }
            }
            elseif ( isset($dados[$nome]) ) $dadosPIX[$nome] = $dados[$nome];
         }

         $curl = $this->prepararCurl();

         $encodedData = json_encode($dadosPIX);

         $url = $this->getURL('pix').'/cob';
         /*Se tiver TXTID então adicionar na URL */
         if ( !isset($dadosPIX['txid']) ) throw new \Exception('Erro ao alterar PIX chave inválida');

         $url .= '/'.$dados['txid'];
         $url .= '?gw-dev-app-key='.$this->appdevkey;

         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'PATCH',
            CURLOPT_POSTFIELDS => $encodedData
         ));

         $resposta = curl_exec($curl);
         curl_close($curl);

         if ( $resposta )
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);
            if ( isset($resultado['erros']) ){
               throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Erro ao alterar PIX não foi possível conectar ao banco');
         }
      }catch(Exception $e){
         throw new \Exception('Erro ao alterar PIX:'.$e->getMessage());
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
      if ( $this->banco=='001' ) $url = 'https://api.hm.bb.com.br/testes-portal-desenvolvedor/v1/boletos-pix/pagar?gw-app-key=95cad3f03fd9013a9d15005056825665';
      else throw new \Exception('Banco ('.$this->banco.') sem função para pagar PIX');

      try{
         $curl = $this->prepararCurl();

         $encodedData = json_encode(array('pix'=>$dados['textoqrcode']));
         curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $encodedData
         ));

         $resposta = curl_exec($curl);
         curl_close($curl);
         \var_dump($resposta);

         if ( $resposta )
         {
            // Recebe os dados do WebService no formato JSON.
            // Realiza o parse da resposta e retorna.
            // Caso seja um valor vazio ou fora do formato, retorna false.
            $resultado = json_decode($resposta,true);
            if ( isset($resultado['erros']) ){
               throw new \Exception(var_export($resultado['erros'],true));
            }
            elseif ( isset($resultado['error']) ){
               throw new \Exception($resultado['message']);
            }
            return $resultado;
         }
         else {
            throw new \Exception('Erro ao pagar PIX não foi possível conectar ao banco');
         }

      }catch(Exception $e){
         throw new \Exception('Erro ao pagar PIX:'.$e->getMessage());
      }
   }
}
