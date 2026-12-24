<?php

/** Добавляем только метаданные. Примеры и имена свойств не участвуют в переводе. */
function describeSchema(array &$schema, array $text, string $path): void
{
    [$schema['title'], $schema['description']] = $text;
    foreach (['properties', 'oneOf', 'anyOf', 'allOf'] as $group) {
        foreach (array_keys($schema[$group] ?? []) as $key) {
            $name = $group === 'properties' ? $key : "$group.$key";
            describeSchema($schema[$group][$key], $text[$name] ?? throw new LogicException("$path.$name"), "$path.$name");
        }
    }
    foreach (['items', 'additionalProperties'] as $key) {
        if (is_array($schema[$key] ?? null)) {
            describeSchema($schema[$key], $text[$key] ?? throw new LogicException("$path.$key"), "$path.$key");
        }
    }
}

/** Параметры и заголовки видны в UI даже без раскрытия схемы. */
function describeParameter(array &$parameter, array $text, string $path): void
{
    $parameter['description'] = $text[1];
    describeSchema($parameter['schema'], $text, $path);
}

/** Ключ summary до перевода задаёт контекст операции. У каждого статуса своя схема. */
function describeOperations(array &$paths, array $catalog): void
{
    foreach ($paths as &$methods) {
        foreach ($methods as &$operation) {
            $key = $operation['summary'];
            $texts = $catalog[$key] ?? throw new LogicException($key);
            foreach (array_keys($operation['parameters'] ?? []) as $index) {
                $name = $operation['parameters'][$index]['name'];
                describeParameter($operation['parameters'][$index], $texts[$name], "$key.$name");
            }
            foreach (array_keys($operation['requestBody']['content'] ?? []) as $type) {
                describeSchema($operation['requestBody']['content'][$type]['schema'], $texts['request'], "$key.request");
            }
            foreach ($operation['responses'] as $status => &$response) {
                foreach (array_keys($response['headers'] ?? []) as $name) {
                    describeParameter($response['headers'][$name], $texts[$name], "$key.$status.$name");
                }
                foreach ($response['content'] as &$media) {
                    describeSchema($media['schema'], $texts[$status], "$key.$status");
                }
            }
        }
    }
}
