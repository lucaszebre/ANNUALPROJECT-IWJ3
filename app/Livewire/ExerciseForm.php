<?php

namespace App\Livewire;

use App\Actions\Exercises\QueueSubmission;
use App\Actions\Exercises\SaveExercise;
use App\Enums\CodeLanguage;
use App\Jobs\RunSubmission;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Lesson;
use App\Models\Submission;
use App\Models\User;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The exercise of a lesson, teacher side (#29): statement, language, starter code, reference
 * solution and input/output tests, visible or hidden. "Enregistrer et tester la solution" saves,
 * then runs the reference solution through the sandbox like a student's submission
 * (`is_reference`), and shows every test's result, hidden ones included.
 *
 * @property-read Exercise|null $exercise
 * @property-read Submission|null $reference
 */
class ExerciseForm extends Component
{
    public const MAX_TESTS = 20;

    public const MAX_TEST_FIELD = 10_000;

    #[Locked]
    public Lesson $lesson;

    public string $language = 'python';

    public string $statement = '';

    public string $starterCode = '';

    public string $solutionCode = '';

    /** Nullable: an emptied number field must reach validation, not break the component. */
    public ?int $timeLimitMs = 2000;

    public ?int $memoryLimitMb = 128;

    /** @var list<array{id: ?string, name: string, stdin: string, expected_stdout: string, is_hidden: bool}> */
    public array $tests = [];

    public function mount(Lesson $lesson): void
    {
        $this->lesson = $lesson;
        $this->authorizeEditing();

        $exercise = $this->exercise;

        if ($exercise === null) {
            $this->addTest();

            return;
        }

        $this->language = $exercise->language->value;
        $this->statement = $exercise->statement;
        $this->starterCode = (string) $exercise->starter_code;
        $this->solutionCode = (string) $exercise->solution_code;
        $this->timeLimitMs = $exercise->time_limit_ms;
        $this->memoryLimitMb = $exercise->memory_limit_mb;
        $this->tests = $exercise->tests
            ->map(fn (ExerciseTest $test) => [
                'id' => $test->id,
                'name' => $test->name,
                'stdin' => (string) $test->stdin,
                'expected_stdout' => $test->expected_stdout,
                'is_hidden' => $test->is_hidden,
            ])
            ->values()
            ->all();
    }

    public function addTest(): void
    {
        if (count($this->tests) >= self::MAX_TESTS) {
            return;
        }

        $this->tests[] = [
            'id' => null,
            'name' => 'Test '.(count($this->tests) + 1),
            'stdin' => '',
            'expected_stdout' => '',
            'is_hidden' => false,
        ];
    }

    public function removeTest(int $index): void
    {
        unset($this->tests[$index]);
        $this->tests = array_values($this->tests);
    }

    public function moveTest(int $index, int $offset): void
    {
        $target = $index + $offset;

        if (! isset($this->tests[$index], $this->tests[$target])) {
            return;
        }

        [$this->tests[$index], $this->tests[$target]] = [$this->tests[$target], $this->tests[$index]];
    }

    public function save(SaveExercise $saveExercise): void
    {
        $this->persist($saveExercise);

        $this->dispatch('toast', type: 'success', message: 'Exercice enregistré.');
    }

    /**
     * Saves, then runs the saved reference solution against the saved tests.
     */
    public function saveAndRun(SaveExercise $saveExercise, QueueSubmission $queue): void
    {
        // Checked before saving: once saved, a refused run would leave the teacher unsure
        // whether their changes were kept (the button is disabled, but a second tab is not).
        if ($this->reference?->isPending()) {
            throw ValidationException::withMessages(['code' => __('The reference run is not finished: nothing was saved. Try again once it is graded.')]);
        }

        $exercise = $this->persist($saveExercise);

        /** @var User $user */
        $user = Auth::user();
        $queue->handle($exercise, $user, (string) $exercise->solution_code, reference: true);

        unset($this->reference);
    }

    /**
     * The teacher's latest run of the reference solution, with every result.
     */
    #[Computed]
    public function reference(): ?Submission
    {
        return $this->exercise?->latestReferenceRun()->with('results.exerciseTest')->first();
    }

    #[Computed]
    public function exercise(): ?Exercise
    {
        return Exercise::query()->where('lesson_id', $this->lesson->id)->first();
    }

    public function render(): View
    {
        return view('livewire.exercise-form', [
            'languages' => collect(CodeLanguage::cases())
                ->mapWithKeys(fn (CodeLanguage $language) => [$language->value => match ($language) {
                    CodeLanguage::Python => 'Python',
                    CodeLanguage::JavaScript => 'JavaScript',
                }])
                ->all(),
            'maxTests' => $this->maxTests(),
        ]);
    }

    private function persist(SaveExercise $saveExercise): Exercise
    {
        // Every Livewire action is its own request: check again.
        $this->authorizeEditing();

        $validated = $this->validate($this->rules());

        $exercise = $saveExercise->handle(
            $this->lesson,
            [
                'language' => $validated['language'],
                'statement' => $validated['statement'],
                'starter_code' => $validated['starterCode'] === '' ? null : $validated['starterCode'],
                'solution_code' => $validated['solutionCode'],
                'time_limit_ms' => $validated['timeLimitMs'],
                'memory_limit_mb' => $validated['memoryLimitMb'],
            ],
            array_map(fn (array $test) => [
                'id' => $test['id'] ?? null,
                'name' => $test['name'],
                'stdin' => $test['stdin'] ?? '',
                'expected_stdout' => $test['expected_stdout'],
                'is_hidden' => (bool) ($test['is_hidden'] ?? false),
            ], array_values($validated['tests'])),
        );

        // New tests got an id: keep it, so the next save updates them instead of adding copies.
        $this->tests = $exercise->tests
            ->map(fn (ExerciseTest $test) => [
                'id' => $test->id,
                'name' => $test->name,
                'stdin' => (string) $test->stdin,
                'expected_stdout' => $test->expected_stdout,
                'is_hidden' => $test->is_hidden,
            ])
            ->values()
            ->all();

        unset($this->exercise, $this->reference);

        return $exercise;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $maxBytes = (int) config('sandbox.max_code_bytes');
        $codeSize = function (string $attribute, mixed $value, Closure $fail) use ($maxBytes): void {
            // The sandbox limit is in bytes (the code travels in an env var), not characters.
            if (is_string($value) && strlen($value) > $maxBytes) {
                $fail(__('Your code is too long (:max KB at most).', ['max' => intdiv($maxBytes, 1024)]));
            }
        };

        return [
            'language' => ['required', Rule::enum(CodeLanguage::class)],
            'statement' => ['required', 'string', 'max:20000'],
            'starterCode' => ['nullable', 'string', $codeSize],
            'solutionCode' => ['required', 'string', $codeSize],
            'timeLimitMs' => ['required', 'integer', 'min:500', 'max:10000'],
            'memoryLimitMb' => ['required', 'integer', 'min:32', 'max:512'],
            // RunSubmission has a fixed time budget for all the tests: a correct solution would
            // fail if they could not all run within it.
            'tests' => ['required', 'array', 'min:1', 'max:'.$this->maxTests()],
            'tests.*.id' => ['nullable', 'string'],
            'tests.*.name' => ['required', 'string', 'max:100'],
            'tests.*.stdin' => ['nullable', 'string', 'max:'.self::MAX_TEST_FIELD],
            'tests.*.expected_stdout' => ['required', 'string', 'max:'.self::MAX_TEST_FIELD],
            'tests.*.is_hidden' => ['boolean'],
        ];
    }

    /**
     * How many tests fit in RunSubmission's time budget with the current time limit.
     */
    private function maxTests(): int
    {
        $worstCaseMs = max(500, $this->timeLimitMs ?? 0) + (int) config('sandbox.startup_grace_ms');

        return max(1, min(self::MAX_TESTS, intdiv(RunSubmission::BUDGET_MS, $worstCaseMs)));
    }

    private function authorizeEditing(): void
    {
        /** @var Course $course */
        $course = $this->lesson->course;

        Gate::authorize('update', $course);
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'statement' => 'énoncé',
            'solutionCode' => 'solution de référence',
            'starterCode' => 'code de départ',
            'timeLimitMs' => 'limite de temps',
            'memoryLimitMb' => 'limite de mémoire',
            'tests' => 'tests',
            'tests.*.name' => 'nom du test',
            'tests.*.expected_stdout' => 'sortie attendue',
            'tests.*.stdin' => 'entrée',
        ];
    }
}
