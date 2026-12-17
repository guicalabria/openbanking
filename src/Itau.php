<?php

namespace OpenBanking;

use Exception;

class Itau
{
   /**
    * Converte o array padrão para o formato exigido pela API do Itaú.
    * ATENÇÃO: alguns códigos (tipo de multa, tipo de juros, instrução de
    * cobrança) foram assumidos com base no seu exemplo de payload ? confirme
    * os valores corretos na documentação da API de cobrança do Itaú.
    */
   public static function montarCorpo(array $dadosBoleto, $sandbox = false): array
   {
      $corpo = array(
         'etapa_processo_boleto'  => $sandbox ? 'validacao' : 'efetivacao',
         'codigo_canal_operacao'  => 'API',
         'beneficiario' => array(
            'id_beneficiario' => isset($dadosBoleto['idBeneficiario']) ? $dadosBoleto['idBeneficiario'] : ''
         ),
         'dado_boleto' => array(
            'descricao_instrumento_cobranca' => 'boleto',
            'tipo_boleto'                    => 'a vista',
            'codigo_carteira'                => isset($dadosBoleto['numeroCarteira']) ? $dadosBoleto['numeroCarteira'] : '',
            'indicador_pagamento_parcial'    => false
         )
      );

      /* Espécie do título
       1- DM (mercantil), 8- DS (serviço), demais mapeamentos conforme
       tabela do Itaú ? ajuste se usar outras espécies */
      if ((int)$dadosBoleto['codigoTipoTitulo'] === 2) $corpo['dado_boleto']['codigo_especie'] = '01';
      elseif ((int)$dadosBoleto['codigoTipoTitulo'] === 4) $corpo['dado_boleto']['codigo_especie'] = '08';
      else $corpo['dado_boleto']['codigo_especie'] = '99';

      /* Valores em centavos, zero à esquerda (18 dígitos, conforme exemplo) */
      $corpo['dado_boleto']['valor_total_titulo'] = self::formatarValor($dadosBoleto['valorOriginal'] ?? 0, 18);
      $corpo['dado_boleto']['valor_abatimento']   = self::formatarValor($dadosBoleto['valorAbatimento'] ?? 0, 3);

      /* Datas no formato ISO (AAAA-MM-DD) */
      if (isset($dadosBoleto['dataEmissao']))
         $corpo['dado_boleto']['data_emissao'] = self::converterDataIso($dadosBoleto['dataEmissao']);

      /* Pagador */
      $pagador = isset($dadosBoleto['pagador']) ? $dadosBoleto['pagador'] : array();
      $ehPessoaFisica = (isset($pagador['tipoInscricao']) && (int)$pagador['tipoInscricao'] === 1);

      $tipoPessoa = array(
         'codigo_tipo_pessoa' => $ehPessoaFisica ? 'F' : 'J'
      );
      // Confirme com a doc do Itaú: para PJ a chave costuma ser
      // 'numero_cadastro_pessoa_juridica' em vez de '..._fisica'
      if ($ehPessoaFisica) $tipoPessoa['numero_cadastro_pessoa_fisica']   = isset($pagador['numeroInscricao']) ? $pagador['numeroInscricao'] : '';
      else                 $tipoPessoa['numero_cadastro_nacional_pessoa_juridica'] = isset($pagador['numeroInscricao']) ? $pagador['numeroInscricao'] : '';

      $corpo['dado_boleto']['pagador'] = array(
         'pessoa' => array(
            'nome_pessoa' => isset($pagador['nome']) ? $pagador['nome'] : '',
            'tipo_pessoa' => $tipoPessoa
         ),
         'endereco' => array(
            'nome_logradouro' => isset($pagador['endereco']) ? $pagador['endereco'] : '',
            'nome_bairro'     => isset($pagador['bairro']) ? $pagador['bairro'] : '',
            'nome_cidade'     => isset($pagador['cidade']) ? $pagador['cidade'] : '',
            'sigla_UF'        => isset($pagador['uf']) ? $pagador['uf'] : '',
            'numero_CEP'      => isset($pagador['cep']) ? preg_replace('/\D/', '', $pagador['cep']) : ''
         )
      );

      /* Dados individuais do título (o Itaú trabalha com array, mesmo que
       seja um único boleto por chamada) */
      $corpo['dado_boleto']['dados_individuais_boleto'] = array(
         array(
            'numero_nosso_numero'    => isset($dadosBoleto['numeroTituloCliente']) ? $dadosBoleto['numeroTituloCliente'] : '',
            'data_vencimento'        => isset($dadosBoleto['dataVencimento']) ? self::converterDataIso($dadosBoleto['dataVencimento']) : '',
            'valor_titulo'           => self::formatarValor($dadosBoleto['valorOriginal'] ?? 0, 18),
            'texto_uso_beneficiario' => isset($dadosBoleto['campoUtilizacaoBeneficiario']) ? $dadosBoleto['campoUtilizacaoBeneficiario'] : '',
            'texto_seu_numero'       => isset($dadosBoleto['numeroTituloBeneficiario']) ? substr($dadosBoleto['numeroTituloBeneficiario'], 0, 10) : ''
         )
      );

      if (isset($dadosBoleto['mensagemBloquetoOcorrencia']))
      {
         $corpo['dado_boleto']['mensagens'] = $dadosBoleto['mensagemBloquetoOcorrencia'];
      }
      /* Desconto */
      $desconto = isset($dadosBoleto['desconto']) ? $dadosBoleto['desconto'] : array('tipo' => 0);
      if ((int)$desconto['tipo'] === 1)
      {
         // Tipo 1: Valor Fixo (R$)
         // Converte Reais para centavos (multiplica por 100) e formata com 17 dígitos
         $valorEmCentavos = round(((float)($desconto['valor'] ?? 0)) * 100);

         $corpo['dado_boleto']['desconto'] = array(
            'codigo_tipo_desconto' => '01',
            'descontos' => array(
               array(
                  'data_desconto' => self::converterDataIso($desconto['dataExpiracao']), // Formato YYYY-MM-DD
                  'valor_desconto' => self::formatarValor($valorEmCentavos, 17)
               )
            )
         );
      }
      elseif ((int)$desconto['tipo'] === 2)
      {
         // Tipo 2: Porcentagem (%)
         // Multiplica por 100000 para ajustar às 5 casas decimais da API e formata com 12 dígitos
         $porcentagemAjustada = round(((float)($desconto['porcentagem'] ?? 0)) * 10000);

         $percentualFormatado = str_pad($porcentagemAjustada, 12, '0', STR_PAD_LEFT); // "000000500000"

         $corpo['dado_boleto']['desconto'] = array(
            'codigo_tipo_desconto' => '02',
            'descontos' => array(
               array(
                  'data_desconto' => self::converterDataIso($desconto['dataExpiracao']), // Formato YYYY-MM-DD
                  'percentual_desconto' => self::formatarValor($porcentagemAjustada, 12)
               )
            )
         );
      }


      /* Multa
       codigo_tipo_multa: 01-valor fixo, 02-percentual, 03-isento (confirme na doc) */
      $multa = isset($dadosBoleto['multa']) ? $dadosBoleto['multa'] : array('tipo' => 0);
      if ((int)$multa['tipo'] === 1)
      {
         $corpo['dado_boleto']['multa'] = array(
            'codigo_tipo_multa'    => '01',
            'quantidade_dias_multa' => 1,
            'valor_multa'     => self::formatarValor($multa['valor'] ?? 0, 12)
         );
      }
      elseif ((int)$multa['tipo'] === 2)
      {
         $porcentagemAjustada = round(((float)($multa['porcentagem'] ?? 0)) * 1000);
         $corpo['dado_boleto']['multa'] = array(
            'codigo_tipo_multa'    => '02',
            'quantidade_dias_multa' => 1,
            'percentual_multa'     => self::formatarValor($porcentagemAjustada, 12)
         );
      }
      else
      {
         $corpo['dado_boleto']['multa'] = array('codigo_tipo_multa' => '03');
      }

      /* Juros de mora
       codigo_tipo_juros: confirme os códigos exatos com a doc do Itaú
       (o "90" do seu exemplo provavelmente é "isento" ou "valor dia") */
      $jurosMora = isset($dadosBoleto['jurosMora']) ? $dadosBoleto['jurosMora'] : array('tipo' => 0);
      if ((int)$jurosMora['tipo'] === 1)
      {
         $corpo['dado_boleto']['juros'] = array(
            'codigo_tipo_juros'    => 93, // valor dia (exemplo)
            'quantidade_dias_juros' => 1,
            'percentual_juros'     => self::formatarValor($jurosMora['valor'] ?? 0, 12)
         );
      }
      elseif ((int)$jurosMora['tipo'] === 2)
      {
         $porcentagemAjustada = round(((float)($jurosMora['porcentagem'] ?? 0)) * 1000);
         $corpo['dado_boleto']['juros'] = array(
            'codigo_tipo_juros'    => 90, // percentual ao mês (exemplo do seu payload)
            'quantidade_dias_juros' => 1,
            'percentual_juros'     => self::formatarValor($porcentagemAjustada, 12)
         );
      }
      else
      {
         $corpo['dado_boleto']['juros'] = array('codigo_tipo_juros' => 91); // isento (exemplo)
      }

      $corpo['dado_boleto']['recebimento_divergente'] = array(
         'codigo_tipo_autorizacao' => '01'
      );

      /* Instrução de protesto/negativação ? mapeamento precisa ser
       confirmado com a tabela oficial do Itaú */
      if (isset($dadosBoleto['quantidadeDiasProtesto']) && (int)$dadosBoleto['quantidadeDiasProtesto'] > 0)
      {
         $diaUtilProtesto = false;
         if (isset($dadosBoleto['diasProtestoUtil']) && $dadosBoleto['diasProtestoUtil'] === true) $diaUtilProtesto = true;

         $corpo['dado_boleto']['instrucao_cobranca'] = array(
            array(
               'codigo_instrucao_cobranca'       => '1',
               'quantidade_dias_apos_vencimento' => (int)$dadosBoleto['quantidadeDiasProtesto'],
               'dia_util'                        => $diaUtilProtesto
            )
         );
      }

      $corpo['dado_boleto']['desconto_expresso'] = false;

      return array('data' => $corpo);
   }

   /** Converte "12,50" ou "12.50" em centavos, zero-padded à esquerda */
   public static function formatarValor($valor, $tamanho)
   {
      $valor = str_replace(',', '.', (string)$valor);
      $centavos = (int) round(((float)$valor) * 100);
      return str_pad((string)$centavos, $tamanho, '0', STR_PAD_LEFT);
   }

   /** Converte data no formato dd.mm.aaaa ou dd/mm/aaaa para aaaa-mm-dd */
   public static function converterDataIso($data)
   {
      $data = str_replace('/', '.', $data);
      $partes = explode('.', $data);
      if (count($partes) !== 3) return $data; // já pode estar em outro formato
      return $partes[2] . '-' . $partes[1] . '-' . $partes[0];
   }
   /**
    * Normaliza a resposta da API do Itaú v2 para a estrutura do Banco do Brasil (cobrancas/v2)
    *
    * @param array $jsonItau Array associativo vindo do json_decode($respostaItau, true)
    * @return array Array formatado no padrão de resposta do Banco do Brasil
    */
   public static function normalizarRetornoBoleto(array $jsonItau): array
   {
      // Aceita tanto o JSON completo quanto o array 'data' ou o item isolado
      if (isset($jsonItau['data'][0]))
      {
         $item = $jsonItau['data'][0];
      }
      elseif (isset($jsonItau[0]))
      {
         $item = $jsonItau[0];
      }
      else
      {
         $item = $jsonItau;
      }

      if (empty($item['dado_boleto']))
      {
         return [];
      }

      $dadoBoleto       = $item['dado_boleto'] ?? [];
      $dadosIndividuais = $dadoBoleto['dados_individuais_boleto'][0] ?? [];
      $pagador          = $dadoBoleto['pagador'] ?? [];
      $beneficiario     = $item['beneficiario'] ?? [];
      $juros            = $dadoBoleto['juros'] ?? [];
      $multa            = $dadoBoleto['multa'] ?? [];

      // Helper interno para formatar datas YYYY-MM-DD -> DD.MM.YYYY
      $fmtData = function (?string $data)
      {
         if (empty($data) || $data === '0000-00-00' || $data === '1970-01-01') return "";
         $timestamp = strtotime($data);
         return $timestamp ? date('d.m.Y', $timestamp) : "";
      };

      // Mapeamento Situação Itaú -> Estado BB
      $mapearEstadoTitulo = function (string $situacao)
      {
         $st = mb_strtoupper(trim($situacao));
         return match ($st)
         {
            'EM ABERTO', 'A VENCER', 'VENCIDA' => 1,
            'PAGA', 'LIQUIDADO'                 => 6,
            'BAIXADA', 'CANCELADA'             => 7,
            'PROTESTADA'                       => 8,
            default                            => 1,
         };
      };

      // Extração inteligente de CPF / CNPJ do Pagador
      $tipoPessoaPagador = $pagador['pessoa']['tipo_pessoa']['codigo_tipo_pessoa'] ?? 'J';
      $docPagador = ($tipoPessoaPagador === 'J')
         ? ($pagador['pessoa']['tipo_pessoa']['numero_cadastro_nacional_pessoa_juridica'] ?? '')
         : ($pagador['pessoa']['tipo_pessoa']['numero_cadastro_nacional_pessoa_fisica'] ?? '');

      // Extração inteligente de CPF / CNPJ do Beneficiário/Sacador
      $tipoPessoaBeneficiario = $beneficiario['tipo_pessoa']['codigo_tipo_pessoa'] ?? 'J';
      $docBeneficiario = ($tipoPessoaBeneficiario === 'J')
         ? ($beneficiario['tipo_pessoa']['numero_cadastro_nacional_pessoa_juridica'] ?? '')
         : ($beneficiario['tipo_pessoa']['numero_cadastro_nacional_pessoa_fisica'] ?? '');

      // Tratamento de e-mail (ignora códigos numéricos/hashes do Itaú)
      $emailPagador = $pagador['email'] ?? '';
      if (!filter_var($emailPagador, FILTER_VALIDATE_EMAIL))
      {
         $emailPagador = '';
      }

      // Limpeza e formatação de CEP (mantém os 8 dígitos com zeros à esquerda)
      $cep = preg_replace('/[^0-9]/', '', $pagador['endereco']['numero_CEP'] ?? '');
      $cepFormatado = str_pad($cep, 8, '0', STR_PAD_LEFT);

      // 1. Extrai o último pagamento (caso existam múltiplos na lista)
      $listaPagamentos = $dadoBoleto['pagamentos_cobranca'] ?? $dadoBoleto['pagamentosCobranca'] ?? [];
      $ultimoPagamento = !empty($listaPagamentos) ? end($listaPagamentos) : [];

      // 2. Obtém o valor pago total
      $valorPago = 0.0;
      if (isset($ultimoPagamento['valor_pago_total_cobranca'])) $valorPago = (float) $ultimoPagamento['valor_pago_total_cobranca'];
      elseif (isset($ultimoPagamento['valorPagoTotalCobranca'])) $valorPago = (float) $ultimoPagamento['valorPagoTotalCobranca'];
      elseif (isset($dadoBoleto['valor_pago_total'])) $valorPago = (float) $dadoBoleto['valor_pago_total'];

      // 3. Obtém a data de crédito / pagamento
      $dataPagamentoRaw = $ultimoPagamento['data_inclusao_pagamento']
         ?? $ultimoPagamento['dataInclusaoPagamento']
         ?? $dadoBoleto['data_pagamento']
         ?? $dadoBoleto['dataPagamento']
         ?? null;

      // Formata a data dividindo pela hora (se for ISO T15:52:00) ou mantendo limpa
      if ($dataPagamentoRaw)
      {
         $dataPagamentoOnly = explode('T', $dataPagamentoRaw)[0];
         $dataCreditoFormatted = $fmtData($dataPagamentoOnly);
      }
      else $dataCreditoFormatted = "";

      // 4. Mapeamento do Código de Tipo de Liquidação
      // Se houver registro de pagamento, define o código de liquidação como 1 (Pagamento / Guichê / Canais)
      $codigoTipoLiquidacao = !empty($ultimoPagamento) || $valorPago > 0 ? 1 : 0;

      $codigoTipoBaixaTitulo = 0; // Valor padrão
      $dataBaixaAutomaticoTitulo = '';
      if (isset($dadoBoleto['baixa']))
      {
         $codigoTipoBaixaTitulo = $dadosBoleto['baixa']['motivo_baixa'] ?? 1;
         $dataBaixaAutomaticoTitulo = $fmtData($dadoBoleto['baixa']['data_inclusao_alteracao_baixa'] ?? '');
      }
      // ----------------------------------------------------
      // MONTAGEM DO ARRAY NO PADRÃO BANCO DO BRASIL
      // ----------------------------------------------------
      return [
         "idBoleto"                                    => $dadoBoleto['idBoleto'] ?? "N",
         "codigoAceiteTituloCobranca"                  => $dadoBoleto['codigo_aceite'] ?? "N",
         "codigoCanalPagamento"                        => 0,
         "codigoDescontoTitulo"                        => 0,
         "codigoEstadoTituloCobranca"                  => $mapearEstadoTitulo($dadosIndividuais['situacao_geral_boleto'] ?? ''),
         "codigoIndicadorEconomico"                    => 9, // 9 = Real (R$)
         "codigoIndicadorEconomicoUtilizadoInadimplencia" => 0,
         "codigoLinhaDigitavel"                        => preg_replace('/[^0-9]/', '', $dadosIndividuais['numero_linha_digitavel'] ?? ''),
         "codigoModalidadeTitulo"                      => 1,
         "codigoNaturezaRecebimento"                   => 0,
         "codigoOcorrenciaCartorio"                    => 0,
         "codigoPrefixoDependenciaCobrador"            => (int) ($dadoBoleto['agencia_depositaria'] ?? 0),
         "codigoPrefixoDependenciaRecebedor"           => 0,
         "codigoResponsavelAtualizacao"                => "",
         "codigoSegundoDescontoTitulo"                 => 0,
         "codigoTerceiroDescontoTitulo"                => 0,
         "codigoTipoBaixaTitulo"                       => $codigoTipoBaixaTitulo,
         "codigoTipoInscricaoSacado"                   => ($tipoPessoaPagador === 'J') ? 2 : 1,
         "codigoTipoInscricaoSacador"                  => ($tipoPessoaBeneficiario === 'J') ? 2 : 1,
         "codigoTipoJuroMora"                          => (int) ($juros['codigo_tipo_juros'] ?? 0),
         "codigoTipoLiquidacao"                        => $codigoTipoLiquidacao,
         "codigoTipoMulta"                             => !empty($multa) ? 1 : 0,
         "codigoTipoTituloCobranca"                    => 2, // 2 = Duplicata Mercantil
         "dataBaixaAutomaticoTitulo"                   => $dataBaixaAutomaticoTitulo,
         "dataCreditoLiquidacao"                       => $dataCreditoFormatted,
         "dataDescontoTitulo"                          => "",
         "dataEmissaoTituloCobranca"                   => $fmtData($dadoBoleto['data_emissao'] ?? null),
         "dataLimiteRecebimentoTitulo"                 => $fmtData($dadosIndividuais['data_limite_pagamento'] ?? null),
         "dataMultaTitulo"                             => $fmtData($multa['data_multa'] ?? null),
         "dataProtestoTituloCobranca"                  => "",
         "dataRecebimentoTitulo"                       => $dataCreditoFormatted,
         "dataRegistroTituloCobranca"                  => $fmtData($dadoBoleto['data_entrada'] ?? null),
         "dataSegundoDescontoTitulo"                   => "",
         "dataTerceiroDescontoTitulo"                  => "",
         "dataVencimentoTituloCobranca"                => $fmtData($dadosIndividuais['data_vencimento'] ?? null),
         "indicadorCobrancaPartilhadoTitulo"           => "N",
         "indicadorPermissaoRecebimentoParcial"        => ($dadoBoleto['pagamento_parcial'] ?? false) ? "S" : "N",
         "nomeBairroSacadoCobranca"                    => $pagador['endereco']['nome_bairro'] ?? "",
         "nomeMunicipioSacadoCobranca"                 => $pagador['endereco']['nome_cidade'] ?? "",
         "nomeSacadoCobranca"                          => $pagador['pessoa']['nome_pessoa'] ?? "",
         "nomeSacadorAvalistaTitulo"                   => $beneficiario['nome_cobranca'] ?? "",
         "numeroCarteiraCobranca"                      => (int) ($dadoBoleto['codigo_carteira'] ?? 0),
         "numeroCepSacadoCobranca"                     => $cepFormatado,
         "numeroContratoCobranca"                      => (int) ($beneficiario['id_beneficiario'] ?? 0),
         "numeroIdentidadeSacadoTituloCobranca"        => "",
         "numeroInscricaoSacadoCobranca"               => $docPagador,
         "numeroInscricaoSacadorAvalista"              => $docBeneficiario,
         "numeroTituloCedenteCobranca"                 => $dadosIndividuais['texto_seu_numero'] ?? "",
         "numeroVariacaoCarteiraCobranca"              => 0,
         "percentualDescontoTitulo"                    => 0,
         "percentualImpostoSobreOprFinanceirasTituloCobranca" => 0,
         "percentualJuroMoraTitulo"                    => (float) ($juros['percentual_juros'] ?? 0),
         "percentualMultaTitulo"                       => (float) ($multa['percentual_multa'] ?? 0),
         "percentualSegundoDescontoTitulo"             => 0,
         "percentualTerceiroDescontoTitulo"            => 0,
         "quantidadeDiaPrazoLimiteRecebimento"         => 0,
         "quantidadeDiaProtesto"                       => 0,
         "quantidadeParcelaTituloCobranca"             => (int) ($dadoBoleto['quantidade_parcelas'] ?? 0),
         "siglaUnidadeFederacaoSacadoCobranca"         => $pagador['endereco']['sigla_UF'] ?? "",
         "textoCampoUtilizacaoCedente"                 => $dadoBoleto['texto_uso_beneficiario'] ?? "",
         "textoCodigoBarrasTituloCobranca"             => $dadosIndividuais['codigo_barras'] ?? "",
         "textoEmailPagador"                           => $emailPagador,
         "textoEnderecoSacadoCobranca"                 => $pagador['endereco']['nome_logradouro'] ?? "",
         "textoMensagemBloquetoTitulo"                 => $dadosIndividuais['mensagens_cobranca'][0]['mensagem'] ?? "",
         "valorAbatimentoTituloCobranca"               => 0,
         "valorAbatimentoTotal"                        => 0,
         "valorAtualTituloCobranca"                    => (float) ($dadosIndividuais['valor_titulo'] ?? 0),
         "valorCreditoCedente"                         => $valorPago,
         "valorDescontoTitulo"                         => 0,
         "valorDescontoUtilizado"                      => 0,
         "valorImpostoSobreOprFinanceirasRecebidoTitulo" => 0,
         "valorImpostoSobreOprFinanceirasTituloCobranca" => 0,
         "valorJuroMoraRecebido"                       => 0,
         "valorJuroMoraTitulo"                         => (float) ($juros['valor_juros'] ?? 0),
         "valorMoedaAbatimentoTitulo"                  => 0,
         "valorMoedaTituloCobranca"                    => 0,
         "valorMultaRecebido"                          => 0,
         "valorMultaTituloCobranca"                    => (float) ($multa['valor_multa'] ?? 0),
         "valorOriginalTituloCobranca"                 => (float) ($dadosIndividuais['valor_titulo'] ?? 0),
         "valorOutroRecebido"                          => 0,
         "valorPagamentoParcialTitulo"                 => 0,
         "valorPagoSacado"                             => $valorPago,
         "valorReajuste"                               => 0,
         "valorSegundoDescontoTitulo"                  => 0,
         "valorTerceiroDescontoTitulo"                 => 0
      ];
   }
   /**
    * Normaliza a resposta de multiplos boletos da API do Itaú v2 para a estrutura do Banco do Brasil (cobrancas/v2)
    *
    * @param array $jsonItau Array associativo vindo do json_decode($respostaItau, true)
    * @return array Array formatado no padrão de resposta do Banco do Brasil
    */
   public static function normalizarListaBoletos(array $jsonItau): array
   {
      // Valida se a chave 'data' com a lista existe
      if (empty($jsonItau['data']) || !is_array($jsonItau['data']))
      {
         return [
            'indicadorContinuidade' => 'N',
            'boletos'               => []
         ];
      }

      // Helper para formatar datas YYYY-MM-DD -> DD.MM.YYYY
      $fmtData = function (?string $data)
      {
         if (empty($data) || $data === '0000-00-00' || $data === '1970-01-01') return "";
         $timestamp = strtotime($data);
         return $timestamp ? date('d.m.Y', $timestamp) : "";
      };

      // Mapeamento Situação Itaú -> [Código Estado BB, Texto Estado BB]
      $mapearEstado = function (string $situacao)
      {
         $st = mb_strtolower(trim($situacao));
         return match ($st)
         {
            'aberto', 'em aberto', 'a vencer', 'vencido' => [1, 'Normal'],
            'em cartorio', 'cartorio'                   => [3, 'Em Cartorio'],
            'pago', 'liquidado'                         => [6, 'Liquidado'],
            'baixado', 'cancelado'                      => [7, 'Baixado'],
            'protestado'                                => [8, 'Protestado'],
            default                                     => [1, 'Normal'],
         };
      };

      // Identifica se há próxima página para o indicador de continuidade
      $pagination  = $jsonItau['pagination'] ?? $jsonItau['page'] ?? [];
      $pageAtual   = (int) ($pagination['page'] ?? 0);
      $totalPaginas = (int) ($pagination['totalPages'] ?? $pagination['total_pages'] ?? 1);

      $indicadorContinuidade = ($totalPaginas > 0 && ($pageAtual + 1) < $totalPaginas) ? 'S' : 'N';

      $boletosNormalizados = [];

      foreach ($jsonItau['data'] as $boleto)
      {
         $situacaoTexto = $boleto['situacao'] ?? '';
         [$codigoEstado, $estadoTexto] = $mapearEstado($situacaoTexto);

         // No BB, 'numeroBoletoBB' costuma mapear o nossoNúmero
         $nossoNumero = $boleto['nossoNumero'] ?? $boleto['nossoNumero'] ?? '';


         $boletosNormalizados[] = [
            'banco'                      => '341',
            'idBoleto'                   => (string) $nossoNumero,
            'dataRegistro'               => $fmtData($boleto['dataEntrada'] ?? $boleto['data_entrada'] ?? null),
            'dataVencimento'             => $fmtData($boleto['dataVencimento'] ?? $boleto['data_vencimento'] ?? null),
            'valorOriginal'              => (float) ($boleto['valor'] ?? 0),
            'carteiraConvenio'           => (int) ($boleto['codigoCarteira'] ?? $boleto['codigo_carteira'] ?? 0),
            'variacaoCarteiraConvenio'   => 0, // Campo específico do BB, mantido 0 para o Itaú
            'codigoEstadoTituloCobranca' => $codigoEstado,
            'estadoTituloCobranca'       => $estadoTexto,
            'contrato'                   => 0,
            'dataMovimento'              => "",
            'dataCredito'                => $fmtData($boleto['dataPagamento'] ?? $boleto['data_pagamento'] ?? null),
            'seuNumero'                  =>  $boleto['seuNumero'] ?? '',
            'valorAtual'                 => (float) ($boleto['valor'] ?? 0),
            'valorPago'                  => (float) ($boleto['valorPagoTotal'] ?? $boleto['valor_pago_total'] ?? 0),
         ];
      }

      return [
         'indicadorContinuidade' => $indicadorContinuidade,
         'boletos'               => $boletosNormalizados
      ];
   }
}
