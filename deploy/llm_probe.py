#!/usr/bin/env python3
"""The one chat request the opt-in model-server check sends, and the reading of its answer.

    llm_probe.py request     the request body on stdout
    llm_probe.py validate STATUS
                             a chat completion on stdin and the HTTP status it came with: the status must
                             be 200 and the answer must parse, match the schema and say something

Exit 0 when satisfied (validate prints the name and the description), 1 with the reason on stderr, 2 on a bad call.
Only the schema keywords the probe's own schema uses are understood.
"""
import json
import re
import sys

SCHEMA = {
    "type": "object",
    "properties": {
        "name": {"type": "string", "minLength": 1, "maxLength": 60},
        "description": {"type": "string", "minLength": 1, "maxLength": 300},
    },
    "required": ["name", "description"],
    "additionalProperties": False,
}
# Masked as the product masks them: no name, place or date reaches a model.
COMMENTS = [
    "My parcel from [ORG] arrived [NUMBER] days after the date I was promised.",
    "[PERSON] at the depot said the van broke down, but nobody told me and the delivery was a week late.",
    "Ordered on [DATE], still not here on [DATE]. Late again, and no tracking update.",
]
MAX_TOKENS = 200
MAX_NAME_WORDS = 6


def request_body():
    prompt = (
        f"Name and describe the theme these customer comments share. The name has at most {MAX_NAME_WORDS} words. "
        "The description is one sentence.\n" + "\n".join(f"- {comment}" for comment in COMMENTS)
    )
    return {
        "messages": [{"role": "user", "content": prompt}],
        "response_format": {"type": "json_schema", "json_schema": {"name": "theme", "strict": True, "schema": SCHEMA}},
        "chat_template_kwargs": {"enable_thinking": False},
        "max_tokens": MAX_TOKENS,
        "temperature": 0,
    }


def schema_errors(schema, value, path="$"):
    """What is wrong with value against schema, for the keywords SCHEMA uses."""
    kind = schema.get("type")
    if kind == "object":
        if not isinstance(value, dict):
            return [f"{path}: not an object"]
        errors = [f"{path}: {key} is missing" for key in schema.get("required", []) if key not in value]
        properties = schema.get("properties", {})
        if schema.get("additionalProperties") is False:
            errors += [f"{path}: {key} is not allowed" for key in value if key not in properties]
        for key, sub in properties.items():
            if key in value:
                errors += schema_errors(sub, value[key], f"{path}.{key}")
        return errors
    if kind == "string":
        if not isinstance(value, str):
            return [f"{path}: not a string"]
        errors = []
        if len(value) < schema.get("minLength", 0):
            errors.append(f"{path}: too short")
        if len(value) > schema.get("maxLength", len(value)):
            errors.append(f"{path}: too long")
        return errors
    return [f"{path}: a type this check does not know"]


def problems(answer, status=200):
    """The faults of a chat completion: an empty list means the status was 200 and the answer parsed,
    matched the schema and is not empty."""
    if status != 200:
        return [f"the server answered HTTP {status}, not 200"]
    try:
        text = answer["choices"][0]["message"]["content"]
    except (KeyError, IndexError, TypeError):
        return ["the answer has no message content"]
    if not isinstance(text, str) or not text.strip():
        return ["the answer is empty"]
    try:
        data = json.loads(text)
    except ValueError:
        return ["the answer is not JSON"]
    errors = schema_errors(SCHEMA, data)
    if errors:
        return errors
    name, description = data["name"].strip(), data["description"].strip()
    if not name or not description:
        return ["the name or the description is blank"]
    if len(name.split()) > MAX_NAME_WORDS:
        errors.append(f"the name has more than {MAX_NAME_WORDS} words")
    if len(re.findall(r"[.!?](?:\s|$)", description)) > 1:
        errors.append("the description is more than one sentence")
    return errors


def main(argv):
    if argv[1:2] == ["request"] and len(argv) == 2:
        print(json.dumps(request_body()))
        return 0
    if argv[1:2] != ["validate"] or len(argv) != 3 or not argv[2].isdigit():
        print(__doc__, file=sys.stderr)
        return 2
    status = int(argv[2])
    try:
        answer = json.load(sys.stdin)
    except ValueError:
        print(f"the response is not JSON (HTTP {status})", file=sys.stderr)
        return 1
    errors = problems(answer, status)
    for line in errors:
        print(line, file=sys.stderr)
    if errors:
        return 1
    data = json.loads(answer["choices"][0]["message"]["content"])
    print(f"{data['name']} | {data['description']}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
