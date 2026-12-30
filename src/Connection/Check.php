<?php

namespace Devium\Assistant\Connection;

use Devium\Assistant\Ai\AiClient;
use Devium\Assistant\Ai\AiProblem;

/** One small real question that shows whether the key, the tools and PDFs work. */
class Check
{
    /** @return array{pdf: bool} */
    public static function run(AiClient $client): array
    {
        if (self::ask($client, true)) {
            return ['pdf' => true];
        }
        if (self::ask($client, false)) {
            return ['pdf' => false];
        }

        throw new AiProblem(__('devium-assistant::messages.errors.no_tools'));
    }

    private static function ask(AiClient $client, bool $pdf): bool
    {
        $word = 'KESTREL';
        $content = $pdf ? [['type' => 'document', 'title' => 'test.pdf', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode(self::pdf($word))]]] : [];
        $content[] = ['type' => 'text', 'text' => $pdf ? 'Call report_word with the single word in this PDF.' : "Call report_word with the word {$word}."];

        try {
            $turn = $client->turn(
                [['type' => 'text', 'text' => 'This is a connection test. Only call the tool.']],
                [['role' => 'user', 'content' => $content]],
                [['name' => 'report_word', 'description' => 'Reports the word.', 'input_schema' => ['type' => 'object', 'properties' => (object) ['word' => ['type' => 'string', 'description' => 'The word.']], 'required' => ['word']]]],
                fn () => null,
            );
        } catch (AiProblem $e) {
            // Some models refuse PDFs with an error, so try once more without one.
            if ($pdf && $e->getMessage() === __('devium-assistant::messages.errors.ai_failed')) {
                return false;
            }
            throw $e;
        }

        return collect($turn['content'])->contains(fn ($b) => $b['type'] === 'tool_use' && str_contains(strtoupper((string) ($b['input']['word'] ?? '')), $word));
    }

    private static function pdf(string $word): string
    {
        $stream = "BT /F1 36 Tf 60 90 Td ({$word}) Tj ET";
        $objects = [
            '<</Type/Catalog/Pages 2 0 R>>',
            '<</Type/Pages/Kids[3 0 R]/Count 1>>',
            '<</Type/Page/Parent 2 0 R/MediaBox[0 0 400 200]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>',
            '<</Length '.strlen($stream).">>\nstream\n{$stream}\nendstream",
            '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = '';
        foreach ($objects as $i => $object) {
            $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }

        return $pdf."xref\n0 6\n0000000000 65535 f \n{$offsets}trailer\n<</Size 6/Root 1 0 R>>\nstartxref\n".strlen($pdf)."\n%%EOF";
    }
}
