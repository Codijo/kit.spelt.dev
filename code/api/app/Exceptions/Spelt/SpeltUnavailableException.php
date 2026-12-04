<?php

namespace App\Exceptions\Spelt;

use RuntimeException;

/**
 * O Spelt não deu uma resposta utilizável (5xx, chave recusada, rede). Existe para os poucos
 * pontos em que "não deu para perguntar" não pode ser lido como "a resposta é não": o SSO é o
 * principal. Nos demais métodos do SpeltClient o contrato segue sendo null + lastError().
 */
class SpeltUnavailableException extends RuntimeException {}
