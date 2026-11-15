from __future__ import annotations

import pytest

from hallvision_edge.clock import FakeClock


@pytest.fixture
def clock() -> FakeClock:
    return FakeClock()
