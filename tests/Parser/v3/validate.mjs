// Автономная проверка формата и ограничений на используемом подмножестве 029.
import fs from 'node:fs'
import {domainToASCII} from 'node:url'
import assert from 'node:assert/strict'
const read = file => new TextDecoder('utf-8',{fatal:true}).decode(fs.readFileSync(file))
const unique = a => assert(Array.isArray(a) && new Set(a).size===a.length)
const valid = s => assert(typeof s==='string' && s.trim() && !s.includes('\0'))
const key = s => s.trim().replace(/\s+/gu,' ').toLowerCase().normalize()
function host(s){
  valid(s)
  assert(s===domainToASCII(s) && s.endsWith('.example') && s.length<=253 && !s.startsWith('www.'))
  for(const label of s.split('.')) assert(/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(label))
}
const projects=JSON.parse(read('projects.json'))
assert.equal(projects.length,5)
unique(projects.map(p=>p.industry))
unique(projects.flatMap(p=>p.participants.map(a=>a.id)))
projects.forEach(({id,industry,participants},i)=>{
  assert.equal(id,i+1)
  valid(industry)
  assert(Array.isArray(participants)&&participants.length===3)
  unique(participants.map(a=>a.domain))
  unique(participants.flatMap((a,j)=>{
    assert.equal(a.id,id*10+j+1)
    assert.equal(a.role,j?'competitor':'brand')
    host(a.domain)
    unique(a.aliases)
    assert(a.aliases.length<=20)
    return [a.name,...a.aliases].map(s=>{
      valid(s)
      assert(s===s.trim().replace(/\s+/gu,' ').normalize() && [...s].length<=150)
      return key(s)
    })
  }))
})
const raw=read('v3.jsonl')
assert(raw.endsWith('\n'))
const rows=raw.trimEnd().split('\n').map(s=>JSON.parse(s))
assert.equal(rows.length,100)
unique(rows.map(r=>r.id))
unique(rows.map(r=>key(r.text)))
const counts=[0,0,0], pairs=[0,0,0], families=new Map()
for(const [i,r] of rows.entries()){
  assert.equal(r.id,'v3-'+String(i+1).padStart(3,'0'))
  assert(Number.isInteger(r.project_id))
  const p=projects.find(x=>x.id===r.project_id)
  assert(p)
  for(const s of [r.family,r.text,r.reason,r.category]) valid(s)
  assert.equal(typeof r.borderline,'boolean')
  families.set(r.family,[...(families.get(r.family)||[]),r])
  assert(Array.isArray(r.metadata_urls))
  for(const url of r.metadata_urls){
    valid(url)
    const u=new URL(url)
    assert(/^https?:$/.test(u.protocol)&&!u.username&&!u.password&&!u.port)
    const h=u.hostname.replace(/^(www\.)+/,'')
    host(h)
    assert(r.expected_hosts.includes(h))
  }
  unique(r.expected_hosts)
  r.expected_hosts.forEach(host)
  const ids=r.expected_participant_ids
  unique(ids)
  ids.forEach(id=>assert(p.participants.some(a=>a.id===id)))
  const b=Number(ids.includes(p.participants[0].id))
  ;[b,ids.length-b,r.expected_hosts.length].forEach((v,j)=>{counts[j]+=Number(v>0);pairs[j]+=v})
}
for(const c of ['variants','overlaps','homonyms','urls','mixed'])
  for(const p of projects) assert.equal(rows.filter(r=>r.category===c&&r.project_id===p.id).length,4)
counts.forEach(n=>assert(n>=45&&n<=55))
assert.equal(families.size,95)
for(const group of families.values()) if(group.length>1){
  assert(group.length===2&&group[0].project_id===group[1].project_id&&group.every(r=>r.borderline))
  assert(group[0].expected_participant_ids.length===0&&group[1].expected_participant_ids.length===1)
}
const words=rows.map(r=>new Set(key(r.text).match(/[\p{L}\d]+/gu)))
const near=[]
for(const [i,a] of words.entries()) for(let j=0;j<i;j++){
  const b=words[j], common=[...a].filter(w=>b.has(w)).length
  if(common/new Set([...a,...b]).size>=0.3 && rows[i].family!==rows[j].family) near.push([j+1,i+1])
}
assert(!/(?:bearer\s+|sk-[\w-]{10,}|-----BEGIN|(?:password|api[_-]?key|token|secret)\s*[:=]|[a-z0-9_-]{32,}|\d{9,})/i.test(raw+read('projects.json')))
console.log({projects:projects.length,rows:rows.length,counts,pairs,families:families.size,near,borderline:rows.filter(r=>r.borderline).length})
