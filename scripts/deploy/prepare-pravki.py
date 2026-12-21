#!/usr/bin/env python3
"""Build a private release delta from the pristine and edited local copies."""
import argparse
import hashlib
import json
import os
import sqlite3
from pathlib import Path


def database(path):
    connection = sqlite3.connect(path.resolve(strict=True).as_uri() + '?mode=rw', uri=True)
    connection.execute('PRAGMA query_only=ON')
    connection.row_factory = sqlite3.Row
    return connection


def by_id(db, query, args=()):
    return {row['id']: dict(row) for row in db.execute(query, args)}


def content(db, workspace):
    return by_id(db, 'SELECT * FROM catalog_asanas WHERE workspace_id=?', (workspace,))


def aliases(db, workspace):
    return {(r['asana_id'], r['normalized_name']): r['name'] for r in db.execute(
        'SELECT n.asana_id,n.normalized_name,n.name FROM catalog_asana_aliases n '
        'JOIN catalog_asanas a ON a.id=n.asana_id WHERE a.workspace_id=?', (workspace,)
    )}


def geometry(source):
    return {**source, 'elements': [
        {k: v for k, v in element.items() if k != 'group_id'} for element in source['elements']
    ]}


def file_hash(db, asset_id, storage):
    path = db.execute('SELECT original_path FROM media_assets WHERE id=?', (asset_id,)).fetchone()[0]
    image = (storage / path).resolve(strict=True)
    if storage not in image.parents:
        raise ValueError('Asset is outside the private storage directory')
    return hashlib.sha256(image.read_bytes()).hexdigest()


def prepare(before, after, storage):
    workspace = before.execute('SELECT workspace_id FROM access_common_catalog WHERE id=1').fetchone()[0]
    previous = content(before, workspace)
    edited = content(after, workspace)
    if previous.keys() != edited.keys() or len(edited) != 353:
        raise ValueError('Unexpected common catalog scope')
    old_aliases, new_aliases = aliases(before, workspace), aliases(after, workspace)
    if not old_aliases.keys() <= new_aliases.keys():
        raise ValueError('The local copy is missing previously published aliases')
    additions = {}
    for (asana, normalized), name in sorted(new_aliases.items()):
        if (asana, normalized) not in old_aliases:
            additions.setdefault(asana, []).append(name)
    cards = []
    for key in sorted(edited):
        old, new = previous[key], edited[key]
        source = json.loads(new['drawing_source'])
        grouped = {e.get('group_id') for e in source['elements']}
        old_hash = file_hash(before, old['current_image_asset_id'], storage)
        if (geometry(source) != geometry(json.loads(old['drawing_source']))
                or file_hash(after, new['current_image_asset_id'], storage) != old_hash
                or len(grouped) != 1 or None in grouped):
            raise ValueError(f'The release would replace server artwork for {key}')
        before_labels = {field: old[field] for field in ('name', 'alternate_name')}
        after_labels = {field: new[field] for field in before_labels}
        cards.append({
            'id': key, 'import_key': old['import_key'], 'expected_revision': old['revision'],
            'before': before_labels, 'after': after_labels,
            'was_archived': old['archived_at'] is not None, 'archive': new['archived_at'] is not None,
            'image_sha256': old_hash, 'drawing_source': source, 'aliases_to_add': additions.get(key, []),
        })

    cycle_id = 'e179e393-62bb-5722-a22b-b96d7d37ce04'
    cycle = dict(after.execute('SELECT id, workspace_id, title FROM practice_mesocycles WHERE id=?', (cycle_id,)).fetchone())
    cycle['weeks'] = [dict(row) for row in after.execute(
        'SELECT id,document_id,position,title FROM practice_mesocycle_weeks WHERE mesocycle_id=? ORDER BY position', (cycle_id,)
    )]
    cycle['folder'] = dict(after.execute(
        'SELECT f.id,f.name,f.user_id FROM practice_program_folders f '
        'JOIN practice_program_folder_cycles c ON c.folder_id=f.id WHERE c.cycle_id=?', (cycle_id,)
    ).fetchone())

    query = 'SELECT id, workspace_id, source_asana_id, image_asset_id FROM practice_card_snapshots'
    old_snapshots, new_snapshots = by_id(before, query), by_id(after, query)
    snapshots = []
    for key, old in sorted(old_snapshots.items()):
        new = new_snapshots.get(key)
        if new and old['source_asana_id'] != new['source_asana_id']:
            if new['source_asana_id'] not in edited or old['image_asset_id'] != new['image_asset_id']:
                raise ValueError(f'Unexpected snapshot change {key}')
            snapshots.append({**old, 'new_source_asana_id': new['source_asana_id']})
    if len(cycle['weeks']) != 5 or len(snapshots) != 376:
        raise ValueError('Unexpected practice scope')
    return {'version': 1, 'workspace_id': workspace, 'cards': cards, 'cycle': cycle, 'snapshots': snapshots}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('pristine', type=Path)
    parser.add_argument('edited', type=Path)
    parser.add_argument('storage', type=Path)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    with database(args.pristine) as before, database(args.edited) as after:
        manifest = prepare(before, after, args.storage.resolve(strict=True))
    with args.output.open('x') as out:
        json.dump(manifest, out, ensure_ascii=False, separators=(',', ':'))
        out.write('\n')
    print(f"{len(manifest['cards'])} cards, {len(manifest['snapshots'])} snapshot references, {len(manifest['cycle']['weeks'])} weeks")


if __name__ == '__main__':
    main()
