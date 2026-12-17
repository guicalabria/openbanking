<?php

namespace OpenBanking;

use Exception;

class Brasil
{
   /**
    * Normaliza a resposta da API do Banco do Brasil
    *
    * @param array $jsonBB Array associativo vindo do json_decode($respostaBB, true)
    * @return array Array formatado no padrão de resposta do Banco do Brasil
    */
   public static function normalizarRetornoBoleto(array $jsonBB): array
   {
      return $jsonBB;
   }
   /**
    * Normaliza a resposta de multiplos boletos da API do Banco do Brasil
    *
    * @param array $jsonBB Array associativo vindo do json_decode($respostaBB, true)
    * @return array Array formatado no padrão de resposta do Banco do Brasil
    */
   public static function normalizarListaBoletos(array $jsonBB): array
   {
      // Valida se a chave 'data' com a lista existe
      if (empty($jsonBB['boletos']) || !is_array($jsonBB['boletos']))
      {
         return [
            'indicadorContinuidade' => 'N',
            'boletos'               => []
         ];
      }

      $boletosNormalizados = ['indicadorContinuidade' => $jsonBB['indicadorContinuidade'] ?? 'N', 'boletos' => []];

      foreach ($jsonBB['boletos'] as $key => $boleto)
      {
         $boletosNormalizados['boletos'][$key] =  $boleto;
         $boletosNormalizados['boletos'][$key]['banco'] = '001';
         $boletosNormalizados['boletos'][$key]['idBoleto'] = $boleto['numeroBoletoBB'] ?? $boleto['numeroBoletoBB'] ?? '';
      }

      return $boletosNormalizados;
   }
}
