<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Provider;

use WebFiori\Ai\Exception\InvalidConfigException;

/**
 * Base configuration class for AI provider clients.
 *
 * Contains common configuration options shared across all providers.
 * Provider-specific configuration classes extend this class.
 *
 * @author Ibrahim
 */
abstract class ClientConfig {
    /**
     * Connection timeout in seconds.
     *
     * @var int
     */
    public readonly int $connectTimeout;

    /**
     * Chat options that must not be sent: a list for every model of the client,
     * or a map from model name to a list.
     *
     * @var array<int, string>|array<string, string[]>
     */
    public readonly array $dropOptions;

    /**
     * The default model to use for chat completions.
     *
     * @var string
     */
    public readonly string $model;

    /**
     * Request timeout in seconds.
     *
     * @var int
     */
    public readonly int $timeout;

    /**
     * Creates a new ClientConfig instance.
     *
     * @param string $model The default model to use for chat completions.
     * @param int $timeout Request timeout in seconds. Default is 30.
     * @param int $connectTimeout Connection timeout in seconds. Default is 10.
     * @param array<int, string>|array<string, string[]> $dropOptions Chat options
     *        (ChatOption keys) that must not be sent to the model, because it refuses
     *        them. A list applies to every model of the client, a map from model
     *        name to a list applies to that model only. The model is the one a call
     *        actually uses, after ChatOption::MODEL and model aliases. Default is none.
     *
     * @throws InvalidConfigException If $dropOptions is not a list of option names
     *         or a map from model name to such a list.
     */
    public function __construct(
        string $model,
        int $timeout = 30,
        int $connectTimeout = 10,
        array $dropOptions = []
    ) {
        $this->model = $model;
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
        $this->dropOptions = self::validateDropOptions($dropOptions);
    }

    /**
     * Returns the chat options that must not be sent to a model.
     *
     * @param string $model The model a call uses.
     *
     * @return string[] The option names, or an empty list.
     */
    public function getDropOptionsFor(string $model): array {
        if (array_is_list($this->dropOptions)) {
            return $this->dropOptions;
        }

        return $this->dropOptions[$model] ?? [];
    }

    /**
     * Converts the configuration to an associative array.
     *
     * Used internally for backward compatibility during migration.
     *
     * @return array<string, mixed> The configuration as an array.
     */
    abstract public function toArray(): array;

    /**
     * Checks that a value is a list of option names.
     *
     * @param mixed $value The value.
     *
     * @return bool True for a list of non-empty strings.
     */
    private static function isOptionList(mixed $value): bool {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $option) {
            if (!is_string($option) || $option === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks the shape of the dropOptions argument.
     *
     * @param array<mixed> $dropOptions The argument.
     *
     * @return array<int, string>|array<string, string[]> The same value.
     *
     * @throws InvalidConfigException If it is neither a list nor a map of lists.
     */
    private static function validateDropOptions(array $dropOptions): array {
        if (self::isOptionList($dropOptions)) {
            return $dropOptions;
        }

        foreach ($dropOptions as $model => $options) {
            if (!is_string($model) || $model === '' || !self::isOptionList($options)) {
                throw new InvalidConfigException(
                    'dropOptions must be a list of option names, or a map from model name to a list of option names.',
                    'dropOptions'
                );
            }
        }

        return $dropOptions;
    }
}
