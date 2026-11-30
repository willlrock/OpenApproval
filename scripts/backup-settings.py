#!/usr/bin/env python3
"""Read web-managed settings as data; never evaluate application-owned shell code."""
import datetime as dt
import json
from pathlib import Path
import re
import sys
from zoneinfo import ZoneInfo


def read_settings(path):
    path = Path(path)
    if not path.exists() and not path.is_symlink():
        return {}
    if path.is_symlink() or not path.is_file() or path.stat().st_size > 16384:
        raise ValueError("Invalid settings file")
    with path.open() as source:
        data = json.load(source)
    return validate_settings(data)


def validate_settings(data, legacy_reserve=256):
    if not isinstance(data, dict) or type(data.get("daily_enabled")) is not bool:
        raise ValueError("Invalid daily switch")
    if not isinstance(data.get("daily_time"), str) or not re.fullmatch(r"(?:[01][0-9]|2[0-3]):[0-5][0-9]", data["daily_time"]):
        raise ValueError("Invalid daily time")
    for key, low, high in [
        ("keep_daily", 1, 3650), ("keep_deploy", 1, 1000),
        ("min_free_mb", 0, 1048576), ("online_attempts", 1, 10),
    ]:
        if type(data.get(key)) is not int or not low <= data[key] <= high:
            raise ValueError("Invalid numeric setting")
    for key in ("keep_local", "keep_offsite"):
        if key in data and (type(data[key]) is not int or not 1 <= data[key] <= 3650):
            raise ValueError("Invalid Docker retention setting")
    if data["min_free_mb"] == 0:
        return {**data, "min_free_mb": legacy_reserve}
    return data


def schedule_due(settings, last_day, now=None):
    now = now or dt.datetime.now(ZoneInfo("Asia/Tashkent"))
    day = now.strftime("%Y-%m-%d")
    due = (settings.get("daily_enabled", True)
           and now.strftime("%H:%M") >= settings.get("daily_time", "02:30")
           and last_day != day)
    return int(due), day


def main():
    settings = read_settings(sys.argv[1])
    marker = Path(sys.argv[2])
    last_day = marker.read_text().strip() if marker.is_file() else ""
    due, day = schedule_due(settings, last_day)
    # Fixed, validated numeric tokens only. '-' retains existing server values.
    print(*(settings.get(key, "-") for key in
            ("keep_daily", "keep_deploy", "min_free_mb", "online_attempts")), due, day)


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, TypeError, RecursionError):
        print("Cannot read backup settings. Repair or save them again in the administrator interface.", file=sys.stderr)
        sys.exit(1)
