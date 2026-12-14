"""Execute compiled Memora queries on a synthetic SQLite fixture, not a MySQL server."""
import json
import re
import sqlite3
import sys
from pathlib import Path

db = sqlite3.connect(':memory:', isolation_level=None)
db.row_factory = sqlite3.Row
db.create_function('UTF8CHAR', -1, lambda *x: bytes(x).decode())
db.create_function('LOCATE', 2, lambda x, y: (str(y).casefold().find(str(x).casefold()) + 1) if y is not None else None)
db.create_function('UNHEX', 1, bytes.fromhex)
db.create_function('REGEXP', 2, lambda pattern, value: int(value is not None and re.search(pattern.replace('[[:alnum:]]', r'\w').replace('[:alnum:]', r'\w'), str(value)) is not None))
db.create_function('IF', 3, lambda cond, yes, no: yes if cond else no)
db.create_function('DATE_FORMAT', 2, lambda value, fmt: str(value)[:7] if value else None)
db.create_function('JSON_UNQUOTE', 1, lambda value: str(json.loads(value)).lower() if json.loads(value) in (True, False) else str(json.loads(value)) if value is not None else None)
def extract(value, path):
	try:
		obj = json.loads(value)
		for key in path.split('.')[1:]: obj = obj[key]
		return json.dumps(obj)
	except (ValueError, KeyError, TypeError): return None
db.create_function('JSON_EXTRACT', 2, extract)
def json_type(value):
	if value is None: return None
	return {str:'STRING', int:'INTEGER', float:'DOUBLE', bool:'BOOLEAN', type(None):'NULL', list:'ARRAY', dict:'OBJECT'}[type(json.loads(value))]
db.create_function('JSON_TYPE', 1, json_type)
for path in (Path(__file__).resolve().parents[3] / 'Memora/local/Schema').glob('*.json'):
	schema = json.loads(path.read_text()); fields = schema['fields']
	if schema['name'] == 'base3system_sysallocview': continue
	cols = ','.join('`'+f['name']+'` '+('INTEGER PRIMARY KEY' if f['name']=='id' and f['type']=='integer' else {'integer':'INTEGER','boolean':'INTEGER','float':'REAL','double':'REAL','decimal':'REAL','binary':'BLOB'}.get(f['type'],'TEXT')) for f in fields)
	field_names = {f['name'] for f in fields}
	if 'entry_id' in field_names and schema['name'] != 'base3system_sysentry':
		cols += ', FOREIGN KEY(entry_id) REFERENCES base3system_sysentry(id) ON DELETE CASCADE'
	if schema['name'].startswith('base3system_entry'):
		cols += ', FOREIGN KEY(id) REFERENCES base3system_sysentry(id) ON DELETE CASCADE'
	unique = {'systype': 'alias', 'sysmodule': 'module', 'sysscope': 'scope', 'systagdesc': 'tag', 'sysmoduletag': 'module,tag', 'sysscopemodule': 'scope,module', 'systagscope': 'tag,scope', 'systypedesc': 'type_id,lang_id'}
	key = unique.get(schema['name'].removeprefix('base3system_'))
	if key: cols += ', UNIQUE('+key+')'
	if schema['name'] == 'base3system_sysalloc':
		cols += ', UNIQUE(entry_id_1,entry_id_2), FOREIGN KEY(entry_id_1) REFERENCES base3system_sysentry(id) ON DELETE CASCADE, FOREIGN KEY(entry_id_2) REFERENCES base3system_sysentry(id) ON DELETE CASCADE'
	db.execute('CREATE TABLE `'+schema['name']+'`('+cols+')')
db.execute('CREATE VIEW base3system_sysallocview AS SELECT id, entry_id_1 AS entry_id, entry_id_2 AS peer_id FROM base3system_sysalloc UNION ALL SELECT id, entry_id_2 AS entry_id, entry_id_1 AS peer_id FROM base3system_sysalloc')
db.execute('PRAGMA foreign_keys=ON')
def add(table, **fields):
	db.execute('INSERT INTO base3system_'+table+'('+','.join('`'+k+'`' for k in fields)+') VALUES('+','.join('?' for _ in fields)+')', tuple(fields.values()))
for i,t in [(1,''),(2,'contact'),(3,'project'),(4,'file'),(5,'tag'),(6,'account')]:
	add('systype',id=i,alias=t,dbtable='base3system_entry'+t if t else '',primary='id')
	add('systypedesc',type_id=i,lang_id=1,name=t,description='Native '+t)
add('syslang',id=1,short='en'); add('syslang',id=2,short='de')
add('sysuser',id=42,lang_id=2)
for i,t,name,arch,grant in [(22,2,'Meyer',0,1),(23,3,'Shooting Berlin',0,None),(24,4,'Photo',0,42),(25,3,'Hidden project',0,99),(26,3,'Archived project',1,1),(27,2,'Hidden intermediate',0,99),(28,5,'Portrait tag',0,1),(29,6,'Account',0,42),(30,3,'Other project',0,1),(31,1,'Remote',0,1)]:
	add('sysentry',id=i,uuid=i.to_bytes(16,'big'),type_id=t,archive=arch,dellock=0,connections=0,etag=i.to_bytes(16,'big'),created='2026-01-02 00:00:00',changed='2026-02-03 00:00:00')
	add('sysname',entry_id=i,lang_id=1,name=name)
	if grant is not None: add('sysuseraccess',entry_id=i,user_id=grant,mode='owner' if grant==99 else 'visitor')
	if t==2: add('entrycontact',id=i,firstname='Anna',lastname=name)
	if t==3: add('entryproject',id=i,name=name,description='Portrait shooting in Berlin',expense=i*10,deadline='2026-12-01')
	if t==4: add('entryfile',id=i,name=name,filename='photo.txt',tmpname='private/location',mime='text/plain',size='5',content='secret inline')
	if t==5: add('entrytag',id=i,tag='portrait')
	if t==6: add('entryaccount',id=i,name=name,data0='secret',description='secret')
add('sysgroupaccess',entry_id=23,group_id=3,mode='visitor')
add('sysname',entry_id=22,lang_id=2,name='Anna Meyer')
for i,tags in [(22,['dancephotography','dancephotographydancer','interesting']), (23,['dancephotography','dancephotographyproject','edited']), (25,['hiddenonly']), (26,['dancephotography','dancephotographyproject']), (30,['other'])]:
	for tag in tags: add('systag',entry_id=i,tag=tag)
add('systagdesc',tag='interesting',description='Promising dancer for future work')
add('sysmodule',module='dancephotographydancer',type_id=2,single=1,description='Dancer')
add('sysmodule',module='dancephotographyshooting',type_id=3,single=1,description='Shooting')
for module,tag in [('dancephotographydancer','dancephotography'),('dancephotographydancer','dancephotographydancer'),('dancephotographyshooting','dancephotography'),('dancephotographyshooting','dancephotographyproject')]: add('sysmoduletag',module=module,tag=tag)
for i,(a,b) in enumerate([(22,23),(23,24),(22,25),(22,28),(22,27),(27,30),(23,26),(22,26)]):
	add('sysalloc',id=i,entry_id_1=min(a,b),entry_id_2=max(a,b))
add('sysmetadata',entry_id=23,name='rating',data='5'); add('sysmetadata',entry_id=23,name='settings',data='{"score":7,"token":"secret"}')
add('sysmetadata',entry_id=29,name='accesstoken',data='"secret"'); add('sysmetadata',entry_id=25,name='hiddenkey',data='1')
add('syscomment',id=1,entry_id=23,user_id=42,comment='Fixture comment',datetime='2026-02-01 00:00:00')
for line in sys.stdin:
	try:
		req=json.loads(line)
		if 'revoke' in req:
			db.execute('DELETE FROM base3system_sysgroupaccess WHERE entry_id=?',(req['revoke'],)); rows=[]
		elif 'seed_pagination' in req:
			add('systype',id=7,alias='address',dbtable='base3system_entryaddress',primary='id')
			add('systypedesc',type_id=7,lang_id=1,name='Address',description='Native address')
			for i in range(1000,1297):
				add('sysentry',id=i,uuid=i.to_bytes(16,'big'),type_id=2 if i==1000 else 7,archive=0,dellock=0,connections=0,etag=i.to_bytes(16,'big'),created='2026-01-02 00:00:00',changed='2026-02-03 00:00:00')
				add('sysname',entry_id=i,lang_id=1,name='Synthetic '+str(i))
				add('sysuseraccess',entry_id=i,user_id=99 if i==1296 else 42,mode='visitor')
				if i==1000: add('entrycontact',id=i,firstname='Synthetic',lastname='Source')
				else:
					add('entryaddress',id=i,name='Location '+str(i),country='de' if i%2 else 'bg',description='x'*6000)
					add('sysalloc',id=i,entry_id_1=1000,entry_id_2=i)
			rows=[]
		else:
			sql=req['sql']
			sql=re.sub(r'CAST\(CHAR\(([^)]*)\) AS CHAR CHARACTER SET UTF8MB4\)',r'UTF8CHAR(\1)',sql)
			sql=sql.replace(' AS CHAR CHARACTER SET UTF8MB4',' AS TEXT')
			sql=re.sub(r' (?:FOR UPDATE|LOCK IN SHARE MODE)\s*$', '', sql)
			sql=sql.replace('INSERT IGNORE INTO','INSERT OR IGNORE INTO')
			# Decode MySQL escaped string literals for SQLite while preserving quoted text.
			sql=re.sub(r"'(?:[^'\\]|\\.|'')*'", lambda m: "'"+re.sub(r"\\([\\'\"0nrZ])",lambda x:{"'":"''",'\\':'\\','n':'\n','r':'\r','0':'\x00','Z':'\x1a','"':'"'}[x[1]],m[0][1:-1])+"'",sql)
			cursor=db.execute(sql)
			rows=[{k:({'blob':v.hex()} if isinstance(v,bytes) else v) for k,v in dict(r).items()} for r in cursor]
			print(json.dumps({'rows':rows,'affected':max(0,cursor.rowcount),'insert_id':cursor.lastrowid}),flush=True)
			continue
		print(json.dumps({'rows':rows,'affected':0,'insert_id':0}),flush=True)
	except Exception as e: print(json.dumps({'error':str(e)}),flush=True)
