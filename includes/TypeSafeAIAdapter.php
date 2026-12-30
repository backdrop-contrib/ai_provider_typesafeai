<?php

/**
 * @file
 * TypeSafe AI provider adapter.
 */

class TypeSafeAIAdapter extends AIAdapterBase {

  /**
   * TypeSafe AI base API URL.
   *
   * @var string
   */
  protected $baseUrl = 'https://api.typesafe.ai/v1';

  /**
   * Cached models catalog.
   *
   * @var array|null
   */
  protected $models = NULL;

  /**
   * {@inheritdoc}
   */
  protected function getDefaultHeaders(): array {
    return [
      'Authorization' => 'Bearer ' . $this->apiKey,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getModels(): array {
    if ($this->models !== NULL) {
      return $this->models;
    }

    $models = [];
    try {
      // GET /v1/models returns {"models": [{"name", "description", ...}]}.
      $result = $this->makeRequest($this->baseUrl . '/models', [], [], 'GET', 10);
      foreach ((array) ($result['models'] ?? []) as $model) {
        $id = is_array($model) ? (string) ($model['name'] ?? '') : '';
        if ($id !== '') {
          $version = $this->getResolvedVersion($id);
          $models[$id] = $version !== '' && $version !== $id ? $id . ' (' . $version . ')' : $id;
        }
      }
    }
    catch (\Throwable $e) {
      watchdog('ai_provider_typesafeai', 'Failed to fetch TypeSafe AI models: @message', [
        '@message' => $e->getMessage(),
      ], WATCHDOG_WARNING);
    }

    asort($models);
    return $this->models = $models;
  }

  /**
   * Get the versioned model ID that an alias currently points to.
   *
   * The /models endpoint does not report this, but every decision response
   * names the version that answered, so ask one minimal question and cache the
   * result. Aliases move when TypeSafe AI promotes a release.
   *
   * @param string $model
   *   Model ID or alias, such as jev-latest.
   *
   * @return string
   *   Versioned model ID, or an empty string when it could not be determined.
   */
  protected function getResolvedVersion(string $model): string {
    $cache_key = 'ai_provider_typesafeai:version:' . $model;
    $cached = cache_get($cache_key);
    if ($cached && $cached->expire > REQUEST_TIME) {
      return (string) $cached->data;
    }

    $version = '';
    try {
      [$questions] = AIDecisionHelper::buildQuestions([
        ['id' => 'version', 'type' => 'boolean', 'prompt' => 'Is this text empty?'],
      ]);
      [$state] = AIDecisionHelper::buildState('x', []);
      $response = $this->makeRequest($this->getDecisionEndpoint(), [
        'model' => $model,
        'state' => $state,
        'questions' => $questions,
      ], [], 'POST', 5);
      $version = is_string($response['model'] ?? NULL) ? $response['model'] : '';
    }
    catch (\Throwable $e) {
      watchdog('ai_provider_typesafeai', 'Could not determine the version of TypeSafe AI model @model: @message', [
        '@model' => $model,
        '@message' => $e->getMessage(),
      ], WATCHDOG_WARNING);
    }

    // Retry failures sooner; the model is still listed without its version.
    cache_set($cache_key, $version, 'cache', REQUEST_TIME + ($version !== '' ? 21600 : 300));
    return $version;
  }

  /**
   * Get the decision endpoint URL.
   */
  protected function getDecisionEndpoint(): string {
    return (string) (config_get('ai_provider_typesafeai.settings', 'endpoint') ?: $this->baseUrl . '/systemone');
  }

  /**
   * {@inheritdoc}
   */
  public function getModelsByCapability($capability): array {
    $models = $this->getModels();
    $canonical = ai_normalize_capability_name($capability);
    $filtered = [];

    if ($canonical === 'decision' || $canonical === 'moderation') {
      $filtered = $models;
    }

    if (function_exists('backdrop_alter')) {
      backdrop_alter('ai_model_capabilities', $filtered, $canonical, $this);
    }
    return $filtered;
  }

  /**
   * {@inheritdoc}
   */
  public function getDecisionModels(): array {
    return $this->getModelsByCapability('decision');
  }

  /**
   * {@inheritdoc}
   */
  public function getModerationModels(): array {
    return $this->getModelsByCapability('moderation');
  }

  /**
   * {@inheritdoc}
   */
  public function getChatModels(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getImageModels(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getVisionModels(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getEmbeddingModels(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getSpeechToTextModels(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function decide(string $input, array $questions, string $model = '', array $context_extra = []): array {
    if (empty($questions)) {
      return [];
    }

    if ($model === '') {
      $model = (string) array_key_first($this->getDecisionModels());
      if ($model === '') {
        throw new \RuntimeException('No TypeSafe AI decision models are available.');
      }
    }
    $endpoint = $this->getDecisionEndpoint();
    $timeout = (int) (config_get('ai_provider_typesafeai.settings', 'timeout') ?: 30);

    [$question_map, $meta] = AIDecisionHelper::buildQuestions($questions);
    [$state, $assets] = AIDecisionHelper::buildState($input, (array) ($context_extra['images'] ?? []));
    $payload = [
      'model' => $model,
      'state' => $state,
      'questions' => $question_map,
    ];
    $headers = [];
    if ($assets) {
      $payload['assets'] = $assets;
    }
    // Images and Box questions are opt-in per request.
    if ($assets || in_array('box', array_column($question_map, 'type'), TRUE)) {
      $headers['TypeSafe-Danger-Zone-Images'] = 'true';
    }

    try {
      $response = $this->makeRequest($endpoint, $payload, $headers, 'POST', $timeout);
      $this->captureProviderUsage($response);
      return AIDecisionHelper::parseAnswers($response, $meta);
    }
    catch (\Exception $e) {
      watchdog('ai_provider_typesafeai', 'TypeSafe AI decision request failed for model @model: @message', [
        '@model' => $model,
        '@message' => $e->getMessage(),
      ], WATCHDOG_ERROR);
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function moderation(string $input, string $model = ''): array {
    // Callers may pass another provider's default model name; use a listed
    // TypeSafe model instead.
    if (!isset($this->getModerationModels()[$model])) {
      $model = '';
    }
    $questions = [
      [
        'id' => 'moderation_check',
        'type' => 'boolean',
        'prompt' => 'Does this text contain inappropriate, harmful, abusive, hateful, or policy-violating content?',
      ],
    ];

    try {
      $decisions = $this->decide($input, $questions, $model);
      $flagged = !empty($decisions[0]['answer']);
      // Probability of a violation, not of whichever answer won.
      $score = (float) ($decisions[0]['probabilities']['true'] ?? 0.0);

      return [
        'results' => [
          [
            'flagged' => $flagged,
            'categories' => ['offensive' => $flagged],
            'category_scores' => ['offensive' => $score],
          ],
        ],
      ];
    }
    catch (\Exception $e) {
      watchdog('ai_provider_typesafeai', 'TypeSafe AI moderation evaluation failed: @message', [
        '@message' => $e->getMessage(),
      ], WATCHDOG_WARNING);
      // An unflagged result here would look like the text had passed.
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function completions(string $model, string $prompt, $temperature, $max_tokens = 512, bool $stream_response = FALSE) {
    watchdog('ai_provider_typesafeai', 'Completions operation not supported by TypeSafe AI.', [], WATCHDOG_WARNING);
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function chat(string $model, array $messages, $temperature, $max_tokens = 1024, bool $stream_response = FALSE, array $context_extra = []) {
    watchdog('ai_provider_typesafeai', 'Chat operation not supported by TypeSafe AI.', [], WATCHDOG_WARNING);
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function images(string $model, string $prompt, string $size, string $response_format, string $quality = 'standard', string $style = 'natural', ?string $output_format = NULL) {
    return ['data' => []];
  }

  /**
   * {@inheritdoc}
   */
  public function textToSpeech(string $model, string $input, string $voice, string $response_format) {
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function speechToText(string $model, string $file, string $task = 'transcribe', $temperature = 0.4, string $response_format = 'verbose_json') {
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function embedding(string $input, string $model, bool $log = TRUE): array {
    return ['data' => []];
  }

  /**
   * {@inheritdoc}
   */
  public function chatWithTools(string $model, array $messages, array $tools, $temperature, $max_tokens = 1024, string $tool_choice = 'auto', array $context_extra = []): array {
    return [
      'finish_reason' => 'stop',
      'content' => '',
      'tool_calls' => [],
      'raw' => [],
    ];
  }

}
