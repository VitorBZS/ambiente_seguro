<?php
declare(strict_types=1);

namespace AmbienteSeguro\AI;

interface AIProviderInterface {
    /**
     * Gera rascunho de boletim em formato JSON validado por schema.
     * Deve implementar timeout de 20s, no máximo 1 retry com backoff de 1s para rede/429/5xx,
     * e fallback determinístico caso a IA falhe.
     *
     * @param array $assessment Dados da avaliação de risco
     * @param array $ragChunks Chunks documentais recuperados via RAG FTS
     * @return array [ 'success' => bool, 'title' => string, 'content' => string, 'source' => 'ai'|'fallback' ]
     */
    public function generateBulletin(array $assessment, array $ragChunks): array;
}

