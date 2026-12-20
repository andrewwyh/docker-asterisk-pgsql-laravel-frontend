#!/usr/bin/env python3
"""Apply an export over SSH on the PBX host. Never write credentials to disk."""
from pathlib import Path
import argparse
import subprocess
import sys

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('action', choices=['install', 'check', 'status'])
action = parser.parse_args().action
command = ['docker', 'compose', 'exec', '-T', 'asterisk', 'python3']
if action == 'status':
    command += ['-c', 'import sys,json; sys.path.insert(0,"/opt"); import sip_worker; print(json.dumps(sip_worker.registrations()))']
else:
    command += ['/opt/sip_worker.py', action]
sys.exit(subprocess.run(command, cwd=Path(__file__).resolve().parents[2]).returncode)
