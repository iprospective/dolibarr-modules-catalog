<?php

namespace App\Classification;

use Anthropic\Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Classification with Claude (official Anthropic PHP SDK). The referential is
 * placed in the system prompt with a cache breakpoint: it is identical for
 * every module, so after the first call it is read from the prompt cache.
 * The answer is constrained by a JSON schema whose refs are an enum of the
 * referential: the model cannot invent a feature.
 *
 * Credentials: the SDK's usual resolution (ANTHROPIC_API_KEY, …). Nothing is
 * logged; the module text sent is public store / repository data.
 */
final class ClaudeModuleClassifier implements ModuleClassifier
{
    private ?Client $client = null;

    public function __construct(
        #[Autowire('%env(default:classifier_default_model:CLASSIFIER_MODEL)%')]
        private readonly string $model = 'claude-opus-5-5',
    ) {
    }

    public function classify(string $moduleText, array $referential): array
    {
        $this->client ??= new Client();

        $lines = [];
        foreach ($referential as $ref => $text) {
            $lines[] = sprintf('- %s : %s', $ref, $text);
        }
        $system = "You classify Dolibarr ERP modules against a referential of features.\n"
            ."Given the public description of ONE module, list the referential features that the module itself implements.\n"
            ."- degree \"complete\": the description clearly says the module provides the feature;\n"
            ."- degree \"partial\": it provides part of it, or a limited version;\n"
            ."- degree \"announced\": only mentioned as planned or optional.\n"
            ."Only list features the module provides, not features it merely uses or depends on. If none apply, return an empty list. "
            ."confidence is your probability (0 to 1) that the mapping is right.\n\nReferential:\n".implode("\n", $lines);

        $message = $this->client->messages->create(
            model: $this->model,
            maxTokens: 4000,
            system: [
                ['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']],
            ],
            messages: [
                ['role' => 'user', 'content' => "Module description:\n\n".$moduleText],
            ],
            outputConfig: [
                'effort' => 'low',
                'format' => [
                    'type' => 'json_schema',
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'features' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'ref' => ['type' => 'string', 'enum' => array_keys($referential)],
                                        'degree' => ['type' => 'string', 'enum' => ['complete', 'partial', 'announced']],
                                        'confidence' => ['type' => 'number'],
                                    ],
                                    'required' => ['ref', 'degree', 'confidence'],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['features'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        );

        $usage = [
            'input' => (int) $message->usage->inputTokens,
            'output' => (int) $message->usage->outputTokens,
            'cache_read' => (int) ($message->usage->cacheReadInputTokens ?? 0),
        ];
        if ('refusal' === $message->stopReason) {
            return ['features' => [], 'refused' => true, 'usage' => $usage];
        }

        $data = null;
        foreach ($message->content as $block) {
            if ('text' === $block->type) {
                $data = json_decode($block->text, true);
                break;
            }
        }
        $features = [];
        foreach ((is_array($data) ? $data['features'] ?? [] : []) as $item) {
            if (isset($referential[$item['ref'] ?? null])) {
                $features[] = [
                    'ref' => (string) $item['ref'],
                    'degree' => (string) $item['degree'],
                    'confidence' => max(0.0, min(1.0, (float) $item['confidence'])),
                ];
            }
        }

        return ['features' => $features, 'refused' => false, 'usage' => $usage];
    }
}
