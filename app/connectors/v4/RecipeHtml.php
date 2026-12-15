<?php
declare(strict_types=1);

function recipeHtml(string $source, ?string $encoding = null): Dom\HTMLDocument
{
    if (!class_exists(Dom\HTMLDocument::class)) throw new AppError('HTML recipes require PHP 8.4 with the DOM extension.');
    try {
        // The HTML tokenizer does not resolve XML entities or load external resources.
        return Dom\HTMLDocument::createFromString($source, LIBXML_NOERROR | Dom\HTML_NO_DEFAULT_NS, $encoding);
    } catch (ValueError) {
        throw new AppError('The HTML response could not be parsed.');
    }
}

function recipeHtmlSelect(Dom\HTMLDocument $document, array $selector): ?Dom\Node
{
    try {
        if (isset($selector['css'])) return $document->querySelector($selector['css']);
        $nodes = @(new Dom\XPath($document))->query($selector['xpath']);
        if ($nodes === false) throw new AppError('XPath must be a valid node selector.');
        return $nodes->item(0);
    } catch (DOMException) {
        throw new AppError('Invalid HTML selector.');
    }
}

function recipeHtmlSelector(mixed $selector): void
{
    if (!is_array($selector) || count($selector) !== 1 || !in_array(array_key_first($selector), ['css','xpath'], true)
        || !is_string($expression = reset($selector)) || trim($expression) === '' || strlen($expression) > 400
        || preg_match('/[\x00-\x1f\x7f]/', $expression)) {
        throw new AppError('Use one CSS or XPath selector of up to 400 bytes.');
    }
    recipeHtmlSelect(recipeHtml('<html></html>'), $selector);
}

function recipeHtmlRule(mixed $rule, array $steps): void
{
    if (!is_array($rule) || array_diff(array_keys($rule), ['step','selector','attribute'])
        || !is_string($rule['step'] ?? null) || !in_array($steps[$rule['step']]['response_type'] ?? '', ['auto','html'], true)) {
        throw new AppError('An HTML mapping must reference an HTML or Auto step.');
    }
    recipeHtmlSelector($rule['selector'] ?? null);
    if (isset($rule['attribute']) && (!is_string($rule['attribute'])
        || !preg_match('/\A[a-zA-Z_][\w:.-]{0,63}\z/D', $rule['attribute']))) {
        throw new AppError('Invalid HTML attribute name.');
    }
}

function recipeHtmlValue(mixed $document, array $rule): ?string
{
    if (!$document instanceof Dom\HTMLDocument) return null;
    $node = recipeHtmlSelect($document, $rule['selector']);
    if (isset($rule['attribute'])) {
        return $node instanceof Dom\Element ? $node->getAttribute($rule['attribute']) : null;
    }
    return $node === null ? null : trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
}

function recipeFormFields(Dom\HTMLDocument $document, array $selector): array
{
    $form = recipeHtmlSelect($document, $selector);
    if (!$form instanceof Dom\Element || $form->localName !== 'form') {
        throw new AppError('The hidden-field selector did not match a form.');
    }
    $fields = [];
    foreach ($form->querySelectorAll('input[type="hidden" i][name]:not([disabled])') as $input) {
        // Respect form ownership and disabled fieldsets.
        if ($input->hasAttribute('form') || $input->closest('fieldset[disabled]') !== null) continue;
        $name = $input->getAttribute('name');
        $value = $input->getAttribute('value') ?? '';
        if ($name === '' || strlen($name) > 128 || strlen($value) > 4096 || count($fields) >= 64) {
            throw new AppError('Hidden form fields exceed the allowed limits.');
        }
        $fields[] = [$name, $value];
    }
    return $fields;
}

function recipeExtendedStep(array $step, array $steps, string $authMode, string $method): array
{
    $type = $step['response_type'] ?? 'auto';
    if (!in_array($type, ['auto','json','html','text','ignore'], true)) throw new AppError('Invalid response type.');
    if (!in_array($type, ['auto','json'], true)
        && (isset($step['root']) || isset($step['account_id']) || !empty($step['expect']) || !empty($step['allow_unwrapped']))) {
        throw new AppError('JSON response controls require a JSON or Auto step.');
    }
    $assertion = $step['assert_html'] ?? null;
    if ($assertion !== null) {
        if (!is_array($assertion) || array_diff(array_keys($assertion), ['present','absent']) || !$assertion
            || !in_array($type, ['auto','html'], true)) throw new AppError('HTML assertions require an HTML or Auto response.');
        foreach ($assertion as $selector) recipeHtmlSelector($selector);
    }
    $form = $step['form'] ?? null;
    if ($method === 'POST' && $authMode === 'form') {
        if (!is_array($form) || array_diff(array_keys($form), ['fields','hidden'])
            || !is_array($form['fields'] ?? null) || count($form['fields']) > 24) {
            throw new AppError('A form POST requires a form.fields object (up to 24 bindings).');
        }
        foreach ($form['fields'] as $name => $value) {
            if (!is_string($name) || !preg_match('/\A[\w.\[\]-]{1,80}\z/D', $name)
                || !is_string($value) || strlen($value) > 160 || preg_match('/[\x00-\x1f\x7f]/', $value)
                || (!in_array($value, ['{username}','{password}','{totp}'], true)
                    && (str_contains($value, '{') || labSensitive($name)))) {
                throw new AppError('Bind sensitive form fields to temporary credentials and use plain literals for other fields.');
            }
        }
        if (isset($form['hidden'])) {
            $hidden = $form['hidden'];
            if (!is_array($hidden) || array_diff(array_keys($hidden), ['step','selector'])
                || !is_string($hidden['step'] ?? null) || $hidden['step'] === $step['id']
                || !in_array($steps[$hidden['step']]['response_type'] ?? null, ['auto','html'], true)) {
                throw new AppError('Hidden fields must reference an earlier HTML or Auto step.');
            }
            recipeHtmlSelector($hidden['selector'] ?? null);
        }
    } elseif ($form !== null) {
        throw new AppError('Form data requires Form login and POST.');
    }
    return ['response_type'=>$type, 'form'=>$form, 'assert_html'=>$assertion];
}
