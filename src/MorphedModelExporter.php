<?php

namespace Comhon\MorphedModelExporter;

use Comhon\MorphedModelExporter\Exceptions\MorphedModelExporterException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class MorphedModelExporter
{
    const QUERY_BUILDER = 'query_builder';

    const MODEL_EXPORTER = 'model_exporter';

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $exporters = [];

    /**
     * @var array<string, \Closure|null>
     */
    private array $modelExporters = [];

    public function __construct()
    {
        if (app()->bound('morphed-model-exporters')) {
            $this->exporters = app('morphed-model-exporters')();
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $exporters
     */
    public function registerExporters(array $exporters): void
    {
        $this->exporters = $exporters;
    }

    public function hasExporters(): bool
    {
        return ! empty($this->exporters);
    }

    public function hasModelExporter(string $modelClass): bool
    {
        return $this->getModelExporter($modelClass) !== null;
    }

    private function buildModelExporter(string $modelClass): ?\Closure
    {
        if (! array_key_exists($modelClass, $this->exporters)) {
            return null;
        }

        $modelExporter = $this->exporters[$modelClass][self::MODEL_EXPORTER] ?? null;
        if (! isset($modelExporter)) {
            throw new MorphedModelExporterException('undefined morphed model exporter');
        }
        $isApiResource = is_string($modelExporter) && is_subclass_of($modelExporter, JsonResource::class);
        if (! $isApiResource && ! ($modelExporter instanceof \Closure)) {
            throw new MorphedModelExporterException('invalid morphed model exporter, it must be a Closure or an API resource class');
        }

        return is_string($modelExporter)
            ? fn ($model) => new $modelExporter($model)
            : $modelExporter;
    }

    public function getModelExporter(string $modelClass): ?\Closure
    {
        if (! array_key_exists($modelClass, $this->modelExporters)) {
            $this->modelExporters[$modelClass] = $this->buildModelExporter($modelClass);
        }

        return $this->modelExporters[$modelClass];
    }

    /**
     * Export the model to be exported through an API.
     *
     * Call the model exported associated with the givven model.
     *
     * @param  mixed  ...$params  additional parameters injected when calling model_exporter closure
     */
    public function exportModel(?Model $model, ...$params): mixed
    {
        if (! $model) {
            return null;
        }

        $exporter = $this->getModelExporter(get_class($model));

        return $exporter ? $exporter($model, ...$params) : throw new MorphedModelExporterException('exporter not defined');
    }

    /**
     * Loads the given relationship for each models in the given collection.
     *
     * The relationship may be a dot-separated path ending with a MorphTo relationship
     * (e.g. 'todo.todoable'): intermediate relationships are loaded like Eloquent loadMissing().
     *
     * Only models for which an exporter is defined will be loaded; models with
     * a null morph type are marked as loaded (null).
     *
     * @template T of Collection<array-key, Model|null>|Model
     *
     * @param  T  $models
     * @param  mixed  ...$params  additional parameters injected when calling query_builder closure
     * @return T
     */
    public function loadMorphedModels(Collection|Model $models, string $morphToRelation, ...$params): Collection|Model
    {
        $collection = new EloquentCollection(
            $models instanceof Model ? [$models] : $models->filter()->all()
        );
        if ($collection->isEmpty()) {
            return $models;
        }

        $segments = explode('.', $morphToRelation);
        $relationName = array_pop($segments);

        foreach ($segments as $segment) {
            $name = explode(':', $segment)[0];
            $related = [];
            foreach ($this->groupByClass($collection) as $group) {
                $group->loadMissing($segment);
                foreach ($group->pluck($name) as $value) {
                    foreach ($value instanceof Collection ? $value->all() : [$value] as $model) {
                        if ($model instanceof Model) {
                            $related[spl_object_id($model)] = $model;
                        }
                    }
                }
            }
            $collection = new EloquentCollection(array_values($related));
        }

        if (! $this->hasExporters()) {
            return $models;
        }

        foreach ($this->groupByClass($collection) as $group) {
            $this->loadMorphTo($group, $relationName, $morphToRelation, $params);
        }

        return $models;
    }

    /**
     * @param  EloquentCollection<array-key, Model>  $models
     * @return list<EloquentCollection<int, Model>>
     */
    private function groupByClass(EloquentCollection $models): array
    {
        $groups = [];
        foreach ($models as $model) {
            $groups[$model::class][] = $model;
        }

        return array_map(fn (array $group) => new EloquentCollection($group), array_values($groups));
    }

    /**
     * Load the given MorphTo relationship on the given models, that must be of the same class.
     *
     * @param  EloquentCollection<int, Model>  $collection
     * @param  array<mixed>  $params
     */
    private function loadMorphTo(EloquentCollection $collection, string $relationName, string $path, array $params): void
    {
        try {
            $relation = $collection->first()?->$relationName();
            if (! $relation instanceof MorphTo) {
                throw new \Exception;
            }
        } catch (\Throwable $th) {
            throw new MorphedModelExporterException("invalid relationship '$path', it must be a MorphTo relationship");
        }

        $morphType = $relation->getMorphType();

        $loadables = $collection->filter(function ($model) use ($morphType) {
            $type = $model->$morphType;

            return ! $type || $this->hasModelExporter(Relation::getMorphedModel($type) ?? $type);
        });
        if ($loadables->isEmpty()) {
            return;
        }

        $constraints = [];
        foreach ($loadables->pluck($morphType)->unique() as $type) {
            if (! $type) {
                continue;
            }
            $class = Relation::getMorphedModel($type) ?? $type;
            $builder = $this->exporters[$class][self::QUERY_BUILDER] ?? null;
            // a type without constraint is still loaded, just without a customized query
            if (! isset($builder)) {
                continue;
            }
            if (! ($builder instanceof \Closure)) {
                throw new MorphedModelExporterException('invalid query builder, it must be a Closure');
            }
            $constraints[$class] = fn (Builder $query) => $builder($query, ...$params);
        }

        $loadables->load([
            $relationName => fn (Relation $morphTo) => $morphTo instanceof MorphTo ? $morphTo->constrain($constraints) : $morphTo,
        ]);
    }
}
