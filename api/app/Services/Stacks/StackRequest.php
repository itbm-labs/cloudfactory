<?php

namespace App\Services\Stacks;

use App\Http\Controllers\Api\ProjectController;
use App\Models\ProjectEnvironment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

/** The checked body of a request of the stacks (docs/stacks.md). The file gets its own checks (StackFile). */
final readonly class StackRequest
{
    public function __construct(
        public ?string $customerId,
        /** The name of the project. */
        public string $project,
        /** The name of the environment, or null. */
        public ?string $environment,
        /** The decoded file, from the raw body. */
        public mixed $stack,
        public bool $prune,
    ) {}

    /**
     * Checks the body fields. The file comes from the raw body, not from $request->input(): the
     * global middleware trims each string and changes "" to null, and the value of an
     * environment variable must arrive as it is in the file. Thus each check of a name in the
     * file must also refuse a final line feed (StackFile).
     *
     * @throws ValidationException
     */
    public static function from(Request $request): self
    {
        // The panel measures the body before it reads the file: the check of StackFile measures
        // the decoded file.
        if (strlen($request->getContent()) > Stacks::MAX_BODY_BYTES) {
            throw ValidationException::withMessages(['stack' => 'The request is larger than 512 KiB. A stack file can have 256 KiB.']);
        }
        $data = $request->validate([
            'customerId' => ['nullable', 'string'],
            'project' => ['required', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u'],
            'environment' => ['sometimes', 'nullable', 'string', 'regex:'.ProjectEnvironment::NAME, Rule::notIn([ProjectEnvironment::PREVIEW])],
            'stack' => ['required'],
            'prune' => ['sometimes', 'boolean'],
        ], [
            'project.regex' => 'Enter the name on one line.',
            'environment.regex' => ProjectController::NAME_MESSAGE,
            'environment.not_in' => 'The environment preview is for the previews of pull requests. Select a different environment.',
        ]);
        try {
            $body = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = null;
        }
        if (! is_array($body) || ! array_key_exists('stack', $body)) {
            throw ValidationException::withMessages(['stack' => 'Send the request as JSON, with the stack file as a JSON object.']);
        }

        return new self(
            $data['customerId'] ?? null,
            $data['project'],
            $data['environment'] ?? null,
            $body['stack'],
            filter_var($data['prune'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }
}
