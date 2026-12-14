<?php

namespace Tests;

use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\Todo;
use App\Models\TrainingSession;
use Comhon\MorphedModelExporter\Facades\MorphedModelExporter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Assert as PHPUnit;
use PHPUnit\Framework\Attributes\DataProvider;

class MorphedModelExporterTest extends TestCase
{
    use RefreshDatabase;

    public static function provideBoolean()
    {
        return [
            [true],
            [false],
        ];
    }

    private function registerShedulableExporters(array $exporters)
    {
        app()->bind('morphed-model-exporters', function () use ($exporters) {
            return new class($exporters)
            {
                public function __construct(private array $exporters) {}

                public function __invoke()
                {
                    return $this->exporters;
                }
            };
        });
    }

    #[DataProvider('provideBoolean')]
    public function test_load_morphed_model_with_exporter_success($useParam)
    {
        $this->registerShedulableExporters([
            TrainingSession::class => [
                'query_builder' => fn ($query, $withProgram = false) => $query->select('id', 'training_program_id')->with($withProgram ? ['program:id,name'] : []),
                'model_exporter' => fn ($model) => $model,
            ],
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        TrainingSession::factory()->has(Todo::factory(), 'todo')->create();
        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $todos = Todo::all();
        $this->assertCount(2, $todos);

        // prepend a null value that should not be taken in account
        $todos->prepend(null);

        $params = $useParam ? [true] : [];
        $result = MorphedModelExporter::loadMorphedModels($todos, 'todoable', ...$params);

        $this->assertTrue($result === $todos);

        $first = $todos->shift();
        $this->assertNull($first);

        foreach ($todos as $todo) {
            $this->assertTrue($todo->relationLoaded('todoable'));
            if ($todo->todoable instanceof TrainingSession) {
                $this->assertNotNull($todo->todoable->training_program_id);
                $this->assertEquals($useParam, $todo->todoable->relationLoaded('program'));
            }
        }
    }

    public function test_load_morphed_unique_model_with_exporter_success()
    {
        $this->registerShedulableExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $todo = Todo::first();

        $this->assertFalse($todo->relationLoaded('todoable'));

        $result = MorphedModelExporter::loadMorphedModels($todo, 'todoable');

        $this->assertTrue($result === $todo);
        $this->assertTrue($todo->relationLoaded('todoable'));
    }

    public function test_load_morphed_model_empty_collection()
    {
        $this->registerShedulableExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        foreach ([collect(), collect([null])] as $models) {
            $this->assertTrue(MorphedModelExporter::loadMorphedModels($models, 'todoable') === $models);
            $this->assertTrue(MorphedModelExporter::loadMorphedModels($models, 'todo.todoable') === $models);
        }
    }

    public function test_load_morphed_model_without_exporter_success()
    {
        TrainingSession::factory()->has(Todo::factory(), 'todo')->create();
        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $todos = Todo::all();
        $this->assertCount(2, $todos);

        MorphedModelExporter::loadMorphedModels($todos, 'todoable');

        foreach ($todos as $todo) {
            $this->assertFalse($todo->relationLoaded('todoable'));
        }
    }

    public function test_load_morphed_model_with_unused_exporter_success()
    {
        $this->registerShedulableExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        TrainingSession::factory()->has(Todo::factory(), 'todo')->create();
        Todo::factory()->create();

        $todos = Todo::all();
        $this->assertCount(2, $todos);

        MorphedModelExporter::loadMorphedModels($todos, 'todoable');

        foreach ($todos as $todo) {
            if ($todo->todoable_type === null) {
                $this->assertTrue($todo->relationLoaded('todoable'));
                $this->assertNull($todo->todoable);
            } else {
                $this->assertFalse($todo->relationLoaded('todoable'));
            }
        }
    }

    public function test_load_morphed_model_only_models_without_exporter_success()
    {
        $this->registerShedulableExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        TrainingSession::factory()->has(Todo::factory(), 'todo')->create();

        $todos = Todo::all();
        MorphedModelExporter::loadMorphedModels($todos, 'todoable');

        $this->assertFalse($todos->first()->relationLoaded('todoable'));
    }

    public function test_load_morphed_model_honors_relation_constraints()
    {
        $this->registerShedulableExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        $appointment = Appointment::factory()->has(Todo::factory(), 'todo')->create();
        $appointment->delete();

        $todos = Todo::all();
        MorphedModelExporter::loadMorphedModels($todos, 'todoable');
        $this->assertTrue($todos->first()->relationLoaded('todoable'));
        $this->assertNull($todos->first()->todoable);

        $todos = Todo::all();
        MorphedModelExporter::loadMorphedModels($todos, 'todoableWithTrashed');
        $this->assertTrue($todos->first()->relationLoaded('todoableWithTrashed'));
        $this->assertNotNull($todos->first()->todoableWithTrashed);
        $this->assertTrue($todos->first()->todoableWithTrashed->is($appointment));
        $this->assertTrue($todos->first()->todoableWithTrashed->trashed());
    }

    #[DataProvider('provideBoolean')]
    public function test_load_morphed_model_through_path_success($useParam)
    {
        $this->registerShedulableExporters([
            TrainingSession::class => [
                'query_builder' => fn ($query, $withProgram = false) => $query->with($withProgram ? ['program:id,name'] : []),
                'model_exporter' => fn ($model) => $model,
            ],
        ]);

        TrainingSession::factory()->has(Todo::factory(), 'todo')->create();
        TrainingSession::factory()->create(); // without todo

        $sessions = TrainingSession::all()->prepend(null);

        $params = $useParam ? [true] : [];
        $result = MorphedModelExporter::loadMorphedModels($sessions, 'todo.todoable', ...$params);

        $this->assertTrue($result === $sessions);
        $this->assertNull($sessions->shift());

        $this->assertTrue($sessions[0]->relationLoaded('todo'));
        $this->assertTrue($sessions[0]->todo->relationLoaded('todoable'));
        $this->assertTrue($sessions[0]->todo->todoable->is($sessions[0]));
        $this->assertEquals($useParam, $sessions[0]->todo->todoable->relationLoaded('program'));

        $this->assertTrue($sessions[1]->relationLoaded('todo'));
        $this->assertNull($sessions[1]->todo);
    }

    public function test_load_morphed_model_through_path_with_mixed_classes()
    {
        $this->registerShedulableExporters([
            TrainingSession::class => [
                'model_exporter' => fn ($model) => $model,
            ],
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        TrainingSession::factory()->has(Todo::factory(), 'todo')->create();
        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $models = TrainingSession::all()->concat(Appointment::all());
        MorphedModelExporter::loadMorphedModels($models, 'todo.todoable');

        foreach ($models as $model) {
            $this->assertNotNull($model->todo);
            $this->assertTrue($model->todo->relationLoaded('todoable'));
            $this->assertTrue($model->todo->todoable->is($model));
        }
    }

    public function test_load_morphed_model_through_morph_to_in_path()
    {
        $this->registerShedulableExporters([
            TrainingSession::class => [
                'model_exporter' => fn ($model) => $model,
            ],
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        TrainingSession::factory()->has(Todo::factory(), 'todo')->create();
        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $todos = Todo::all();
        MorphedModelExporter::loadMorphedModels($todos, 'todoable.todo.todoable');

        foreach ($todos as $todo) {
            $this->assertTrue($todo->todoable->relationLoaded('todo'));
            $this->assertTrue($todo->todoable->todo->is($todo));
            $this->assertTrue($todo->todoable->todo->relationLoaded('todoable'));
        }
    }

    public function test_load_morphed_model_through_path_without_exporter_for_type()
    {
        $this->registerShedulableExporters([
            TrainingSession::class => [
                'model_exporter' => fn ($model) => $model,
            ],
        ]);

        $appointment = Appointment::factory()->has(Todo::factory(), 'todo')->create();

        MorphedModelExporter::loadMorphedModels($appointment, 'todo.todoable');

        $this->assertTrue($appointment->relationLoaded('todo'));
        $this->assertFalse($appointment->todo->relationLoaded('todoable'));
    }

    public function test_load_morphed_model_through_path_without_any_exporter()
    {
        $appointment = Appointment::factory()->has(Todo::factory(), 'todo')->create();

        MorphedModelExporter::loadMorphedModels($appointment, 'todo.todoable');

        $this->assertTrue($appointment->relationLoaded('todo'));
        $this->assertFalse($appointment->todo->relationLoaded('todoable'));
    }

    public function test_load_morphed_model_through_path_keeps_loaded_relations()
    {
        $this->registerShedulableExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $appointment = Appointment::with('todo')->first();
        $todo = $appointment->todo;

        MorphedModelExporter::loadMorphedModels($appointment, 'todo.todoable');

        $this->assertTrue($appointment->todo === $todo);
        $this->assertTrue($todo->relationLoaded('todoable'));
    }

    public function test_load_morphed_model_through_path_with_columns()
    {
        $this->registerShedulableExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        $appointment = Appointment::factory()->has(Todo::factory(), 'todo')->create();

        MorphedModelExporter::loadMorphedModels($appointment, 'todo:id,todoable_type,todoable_id.todoable');

        $this->assertNull($appointment->todo->title);
        $this->assertTrue($appointment->todo->relationLoaded('todoable'));
    }

    public function test_export_morphed_models()
    {
        $this->registerShedulableExporters([
            TrainingSession::class => [
                'query_builder' => fn ($query) => $query->with('program:id,name')->select('id', 'training_program_id'),
                'model_exporter' => function ($model, $context = null) {
                    if ($context == 'insert_value') {
                        $model->inserted_value = 'value';
                    }

                    return $model;
                },
            ],
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        $trainingSession = TrainingSession::factory()->has(Todo::factory(), 'todo')->create();
        $appointment = Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $todos = Todo::orderBy('id')->get();
        $this->assertCount(2, $todos);

        MorphedModelExporter::loadMorphedModels($todos, 'todoable');

        $exported = MorphedModelExporter::exportModel($todos[0]->todoable, 'insert_value');
        $this->assertInstanceOf(Model::class, $exported);
        PHPUnit::assertEquals([
            'id' => $trainingSession->id,
            'training_program_id' => $trainingSession->training_program_id,
            'program' => [
                'id' => $trainingSession->program->id,
                'name' => $trainingSession->program->name,
            ],
            'inserted_value' => 'value',
        ], $exported->toArray());

        $exported = MorphedModelExporter::exportModel($todos[1]->todoable, 'insert_value');
        $this->assertInstanceOf(AppointmentResource::class, $exported);
        $this->assertEquals([
            'id' => $appointment->id,
            'created_at' => $appointment->created_at,
        ], $exported->toArray(null));
    }

    public function test_export_morphed_model_null()
    {
        $this->assertNull(MorphedModelExporter::exportModel(null));
    }

    public function test_get_exporter_undefined()
    {
        MorphedModelExporter::registerExporters([
            Appointment::class => null,
        ]);

        $this->expectExceptionMessage('undefined morphed model exporter');
        MorphedModelExporter::getModelExporter(Appointment::class);
    }

    public function test_get_exporter_invalid()
    {
        MorphedModelExporter::registerExporters([
            Appointment::class => [
                'model_exporter' => 'foo',
            ],
        ]);

        $this->expectExceptionMessage('invalid morphed model exporter, it must be a Closure or an API resource class');
        MorphedModelExporter::getModelExporter(Appointment::class);
    }

    public function test_load_morphed_model_invalid_query_builder()
    {
        MorphedModelExporter::registerExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
                'query_builder' => 'foo',
            ],
        ]);

        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $this->expectExceptionMessage('invalid query builder, it must be a Closure');
        MorphedModelExporter::loadMorphedModels(Todo::all(), 'todoable');
    }

    public function test_load_morph_model_invalid_relation_not_morph_to()
    {
        MorphedModelExporter::registerExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        $this->expectExceptionMessage("invalid relationship 'creator', it must be a MorphTo relationship");
        MorphedModelExporter::loadMorphedModels(collect([Todo::factory()->create()]), 'creator');
    }

    public function test_load_morph_model_invalid_relation_doesnt_exist()
    {
        MorphedModelExporter::registerExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        $this->expectExceptionMessage("invalid relationship 'foo', it must be a MorphTo relationship");
        MorphedModelExporter::loadMorphedModels(collect([Todo::factory()->create()]), 'foo');
    }

    public function test_load_morph_model_invalid_path_last_relation_not_morph_to()
    {
        MorphedModelExporter::registerExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        $appointment = Appointment::factory()->has(Todo::factory(), 'todo')->create();

        $this->expectExceptionMessage("invalid relationship 'todo.creator', it must be a MorphTo relationship");
        MorphedModelExporter::loadMorphedModels($appointment, 'todo.creator');
    }

    public function test_load_morph_model_invalid_path_last_relation_existing_not_morph_to()
    {
        MorphedModelExporter::registerExporters([
            Appointment::class => [
                'model_exporter' => AppointmentResource::class,
            ],
        ]);

        Appointment::factory()->has(Todo::factory(), 'todo')->create();

        // 'todo' exists on Appointment but is a MorphOne relationship
        $this->expectExceptionMessage("invalid relationship 'todoable.todo', it must be a MorphTo relationship");
        MorphedModelExporter::loadMorphedModels(Todo::all(), 'todoable.todo');
    }
}
