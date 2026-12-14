<?php

namespace Comhon\MorphedModelExporter\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void registerExporters(array<string, array<string, mixed>> $exporters)
 * @method static bool hasExporters()
 * @method static bool hasModelExporter(string $modelClass)
 * @method static \Closure|null getModelExporter(string $modelClass)
 * @method static mixed exportModel(\Illuminate\Database\Eloquent\Model|null $model, ...$params)
 * @method static \Illuminate\Support\Collection<array-key, \Illuminate\Database\Eloquent\Model|null>|\Illuminate\Database\Eloquent\Model loadMorphedModels(\Illuminate\Support\Collection<array-key, \Illuminate\Database\Eloquent\Model|null>|\Illuminate\Database\Eloquent\Model $models, string $morphToRelation, ...$params) load a MorphTo relationship, or a dot-separated path ending with a MorphTo relationship
 *
 * @see \Comhon\MorphedModelExporter\MorphedModelExporter
 */
class MorphedModelExporter extends Facade
{
    protected static function getFacadeAccessor()
    {
        return \Comhon\MorphedModelExporter\MorphedModelExporter::class;
    }
}
