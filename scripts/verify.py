#!/usr/bin/env python3
# -*- coding: utf-8 -*-
import os, re, shutil, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FORBIDDEN = [
    r'taurus', r'таурус', r'ekb', r'екатеринбург', r'665914603527',
    r'тет[её]ркин', r'котова', r'чистякова', r'шняк', r'романова',
    r'азина', r'быковых', r'114377674', r'91\.201\.52', r'91\.201\.54',
    r'902\s*873', r'912\s*259', r'900\s*206', r'joomla', r'tau_', r'com_taurus'
]

def check_php_balance(path, code):
    st, sq, dq, lc, bc, i, n = [], False, False, False, False, 0, len(code)
    pairs = {'{':'}','(':')','[':']'}
    cmap = {v:k for k,v in pairs.items()}
    while i < n:
        ch = code[i]; nxt = code[i+1] if i+1 < n else ''
        if lc:
            if ch == '\n': lc = False
        elif bc:
            if ch == '*' and nxt == '/': bc = False; i += 1
        elif sq:
            if ch == '\\': i += 1
            elif ch == "'": sq = False
        elif dq:
            if ch == '\\': i += 1
            elif ch == '"': dq = False
        else:
            if ch == '/' and nxt == '/': lc = True; i += 1
            elif ch == '#': lc = True
            elif ch == '/' and nxt == '*': bc = True; i += 1
            elif ch == "'": sq = True
            elif ch == '"': dq = True
            elif ch in pairs: st.append(ch)
            elif ch in cmap:
                assert st and st[-1] == cmap[ch], f'{path}: brace mismatch at {i}'
                st.pop()
        i += 1
    assert not st and not sq and not dq and not bc, f'{path}: unclosed block/quote'
    fn_pat = re.compile(r'function\s+(\w+)\s*\([^)]*\)\s*:\s*([?\w\\]+)\s*\{')
    ms = list(fn_pat.finditer(code))
    for k, m in enumerate(ms):
        if m.group(2) == 'void':
            nxt = ms[k+1].start() if k+1 < len(ms) else len(code)
            rets = re.findall(r'\breturn\s+[^;]+;', code[m.end():nxt])
            assert not rets, f'{path}: void {m.group(1)} returns value: {rets}'

leaks = []
php_files = []
for r, ds, fs in os.walk(ROOT):
    ds[:] = [d for d in ds if d != '.git']
    for fn in sorted(fs):
        if fn in ('.DS_Store', 'Thumbs.db'):
            continue
        p = os.path.join(r, fn)
        rel = os.path.relpath(p, ROOT)
        if rel == 'scripts/verify.py':
            continue
        data = open(p, encoding='utf-8').read()
        for pat in FORBIDDEN:
            if re.search(pat, data, re.I):
                leaks.append((rel, pat))
        if fn.endswith('.php'):
            check_php_balance(rel, data)
            php_files.append(p)

assert not leaks, f'Leaks detected: {leaks}'
if shutil.which('php'):
    for p in php_files:
        subprocess.run(['php', '-l', p], check=True)
print(f'VERIFY_OK: checked {len(php_files)} PHP files, 0 leaks')
