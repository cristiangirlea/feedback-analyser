import ast
import os
import re
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))


def read(*path):
    with open(os.path.join(ROOT, *path), encoding="utf-8") as handle:
        return handle.read()


class AddressRuleTest(unittest.TestCase):
    """The app ends a run whose draft it refuses, so the analyst has to refuse the same drafts."""

    def test_the_analyst_and_the_app_refuse_the_same_addresses(self):
        analyst = next(
            node.value.args[0].value
            for node in ast.parse(read("analyst", "src", "analyst", "investigation.py")).body
            if isinstance(node, ast.Assign) and node.targets[0].id == "ADDRESS"
        )
        app = re.search(r"preg_match\('~(@.+)~iu'", read("app", "app", "Investigations", "Brief.php")).group(1)
        # The analyst's first alternative is a token's pattern, which the app takes from its own class.
        self.assertEqual(analyst.split("|", 1)[1], re.sub(r"\\x\{([0-9a-f]{4})\}", r"\\u\1", app))


if __name__ == "__main__":
    unittest.main()
