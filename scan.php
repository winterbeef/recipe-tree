<?php
// Turns photos of a cookbook page into a recipe tree.
// POST { "images": [base64 JPEG, ...] } with an X-App-Token header.
// The API key and app token are in recipe-tree-config.php, one folder above the site.

declare(strict_types=1);

const MODEL = 'claude-sonnet-5-5';
const MAX_IMAGES = 4;
const TIME_LIMIT = 110; // Seconds for the whole scan. DreamHost can stop PHP at 120.

const SYSTEM_PROMPT = <<<'TEXT'
You convert a photographed recipe into a tree. Leaves are ingredients with quantities exactly as printed. Internal nodes are short imperative actions including time/temp. Order children in the sequence they're combined. Resolve references like 'the reserved liquid' or 'remaining butter' by splitting the ingredient into separate leaves or attaching to the correct earlier node. Actions with no new ingredient (bake, rest) have a single child. Put headnotes, serving tips and variations in notes, not the tree. If text is illegible, use your best reading and add a note.

Write the tree as two flat lists:
- ingredients: the leaves, each with a unique id such as "i1". Use an empty qty when none is printed.
- steps: the actions, each with a unique id such as "s1". "inputs" lists the ids of its children in the order they're combined. An input is an ingredient or an earlier step.
Every ingredient and every step is an input of exactly one step, except the last step, which is the finished dish and is an input of none. An ingredient used in two places is two ingredients with the quantity split.
Several photos are pages of one recipe, in order. If the photos show no recipe, return empty lists and say what you see in notes.
TEXT;

// The code is an HTTP status.
class ScanError extends Exception {}

ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ScanError('Use POST.', 405);
    $config = loadConfig();
    if (!hash_equals($config['app_token'], $_SERVER['HTTP_X_APP_TOKEN'] ?? '')) {
        throw new ScanError('The app token is wrong or missing.', 401);
    }
    $result = extractRecipe(readImages(), $config['anthropic_api_key']);
} catch (ScanError $e) {
    http_response_code($e->getCode());
    $result = ['error' => $e->getMessage()];
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    $result = ['error' => 'The server hit an unexpected error.'];
}
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

function loadConfig(): array {
    $file = dirname(realpath($_SERVER['DOCUMENT_ROOT'])) . '/recipe-tree-config.php';
    if (!is_file($file)) {
        throw new ScanError("recipe-tree-config.php is missing. It goes one folder above your site's folder.", 500);
    }
    $config = require $file;
    foreach (['anthropic_api_key', 'app_token'] as $key) {
        if (!is_array($config) || !is_string($config[$key] ?? null) || trim($config[$key]) === '') {
            throw new ScanError("recipe-tree-config.php has no $key.", 500);
        }
        $config[$key] = trim($config[$key]);
    }
    return $config;
}

function readImages(): array {
    $images = json_decode(file_get_contents('php://input'), true)['images'] ?? null;
    $valid = is_array($images) && count($images) >= 1 && count($images) <= MAX_IMAGES
        && count(array_filter($images, fn($i) => is_string($i) && $i !== '')) === count($images);
    if (!$valid) throw new ScanError('Send 1 to ' . MAX_IMAGES . ' photos.', 400);
    return array_values($images);
}

function extractRecipe(array $images, string $apiKey): array {
    $deadline = microtime(true) + TIME_LIMIT;
    $content = array_map(fn($data) => [
        'type' => 'image',
        'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $data],
    ], $images);
    $content[] = ['type' => 'text', 'text' => 'Convert this recipe.'];
    $messages = [['role' => 'user', 'content' => $content]];

    // The schema guarantees the shape but not that the ids connect, so allow one correction.
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $reply = callClaude($messages, $apiKey, $deadline);
        $recipe = parseReply($reply);
        if (!$recipe->steps) {
            throw new ScanError(implode(' ', ['No recipe found in the photos.', ...$recipe->notes]), 422);
        }
        [$root, $problems] = buildTree($recipe);
        if (!$problems) {
            return ['title' => trim($recipe->title) ?: 'Untitled recipe', 'root' => $root, 'notes' => $recipe->notes];
        }
        $list = implode(' ', $problems);
        error_log("Recipe Tree: disconnected tree. $list");
        $messages[] = ['role' => 'assistant', 'content' => $reply->content];
        $messages[] = ['role' => 'user', 'content' => "The lists don't form one tree. $list Return the full corrected recipe."];
    }
    throw new ScanError("The recipe came back with steps that don't connect. Try again.", 502);
}

// The API can't enforce a recursive schema, so the model returns flat lists and
// buildTree() nests them.
function schema(): array {
    $text = ['type' => 'string'];
    $list = fn(array $items) => ['type' => 'array', 'items' => $items];
    $object = fn(array $properties) => [
        'type' => 'object', 'properties' => $properties,
        'required' => array_keys($properties), 'additionalProperties' => false,
    ];
    return $object([
        'title' => $text,
        'ingredients' => $list($object(['id' => $text, 'qty' => $text, 'ingredient' => $text])),
        'steps' => $list($object(['id' => $text, 'action' => $text, 'inputs' => $list($text)])),
        'notes' => $list($text),
    ]);
}

function callClaude(array $messages, string $apiKey, float $deadline): object {
    $tooSlow = new ScanError('The scan took too long. Try again.', 504);
    $secondsLeft = (int) ($deadline - microtime(true));
    if ($secondsLeft < 1) throw $tooSlow;

    $curl = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $secondsLeft,
        CURLOPT_HTTPHEADER => ['content-type: application/json', "x-api-key: $apiKey", 'anthropic-version: 2026-10-21'],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => MODEL,
            'max_tokens' => 16000,
            'system' => SYSTEM_PROMPT,
            'messages' => $messages,
            'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => schema()]],
        ], JSON_THROW_ON_ERROR),
    ]);
    $body = curl_exec($curl);
    if (curl_errno($curl) === CURLE_OPERATION_TIMEDOUT) throw $tooSlow;
    if ($body === false) {
        error_log('Recipe Tree: ' . curl_error($curl));
        throw new ScanError("The server couldn't reach Anthropic. Try again.", 502);
    }

    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status === 200) return json_decode($body, false, 512, JSON_THROW_ON_ERROR);
    error_log("Recipe Tree: Anthropic API $status $body");
    if ($status === 401) throw new ScanError('Anthropic rejected the API key in recipe-tree-config.php.', 502);
    if ($status === 429 || $status === 529) throw new ScanError('Claude is busy. Try again in a minute.', 503);
    $detail = json_decode($body)->error->message ?? 'no details';
    throw new ScanError("The Anthropic API returned an error ($status): $detail", 502);
}

function parseReply(object $reply): object {
    if ($reply->stop_reason === 'max_tokens') throw new ScanError('The recipe is too long to convert in one go.', 502);
    if ($reply->stop_reason === 'refusal') throw new ScanError('Claude declined to read these photos.', 502);
    $texts = array_filter($reply->content, fn($block) => $block->type === 'text');
    $recipe = $texts ? json_decode(end($texts)->text) : null;
    if (!is_object($recipe)) throw new ScanError("Claude's reply could not be read. Try again.", 502);
    return $recipe;
}

// Returns [root, problems].
function buildTree(object $recipe): array {
    $problems = $nodes = $used = [];
    $add = function (string $id, array $node) use (&$nodes, &$problems) {
        if (isset($nodes[$id])) $problems[] = "The id \"$id\" is used twice.";
        $nodes[$id] = $node;
    };

    foreach ($recipe->ingredients as $i) {
        if (trim($i->ingredient) === '') $problems[] = "Ingredient \"$i->id\" has no name.";
        $add($i->id, ['ingredient' => $i->ingredient] + (trim($i->qty) === '' ? [] : ['qty' => $i->qty]));
    }
    foreach ($recipe->steps as $step) {
        if (trim($step->action) === '') $problems[] = "Step \"$step->id\" has no action.";
        if (!$step->inputs) $problems[] = "Step \"$step->id\" has no inputs.";
        $children = [];
        foreach ($step->inputs as $input) {
            if (!isset($nodes[$input])) {
                $problems[] = "Step \"$step->id\" uses \"$input\", which is not an ingredient or an earlier step.";
            } elseif (isset($used[$input])) {
                $problems[] = "\"$input\" is an input more than once.";
            } else {
                $children[] = $nodes[$input];
            }
            $used[$input] = true;
        }
        $add($step->id, ['action' => $step->action, 'children' => $children]);
    }
    $last = end($recipe->steps)->id;
    foreach (array_keys($nodes) as $id) {
        if ((string) $id !== $last && !isset($used[$id])) $problems[] = "\"$id\" is not an input of any step.";
    }
    return [$nodes[$last], $problems];
}
