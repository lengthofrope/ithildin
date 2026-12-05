<?php

namespace Tests\Support;

use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\Models\ModelProvider;
use App\Models\ProviderModel;

/**
 * An embeddings-only test driver that fails every call whose inputs contain the marker word and otherwise embeds through the shared fake driver, so one model or one note can fail while the rest succeeds.
 */
class MarkerFailingEmbeddingsDriver implements EmbeddingsDriver
{
    public const NAME = 'marker_failing';

    public const MARKER = 'unembeddable';

    /**
     * @param FakeModelDriver $fake The shared fake that embeds and records the calls that do not fail.
     */
    public function __construct(private readonly FakeModelDriver $fake)
    {
    }

    /**
     * Pass every connection check.
     */
    public function check(ModelProvider $provider): void
    {
    }

    /**
     * Throw a server error when an input contains the marker, otherwise return the fake driver's vectors.
     *
     * @param list<string> $inputs
     * @return list<list<float>>
     */
    public function embed(ProviderModel $model, array $inputs, EmbeddingPurpose $purpose): array
    {
        foreach ($inputs as $input) {
            if (str_contains($input, self::MARKER)) {
                throw new ModelHttpError(500, "Model {$model->name} cannot embed this text.");
            }
        }

        return $this->fake->embed($model, $inputs, $purpose);
    }
}
