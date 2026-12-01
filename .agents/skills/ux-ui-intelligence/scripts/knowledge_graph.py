#!/usr/bin/env python3
"""Portable deterministic graph retrieval for ux-ui-intelligence."""
from __future__ import annotations
import argparse,json,re,sys
import unicodedata
from collections import Counter,deque
from pathlib import Path
HERE=Path(__file__).resolve().parents[1]; TAXONOMY=HERE/'references'/'taxonomy.json'; GENERATED=HERE/'references'/'generated'
STOP_WORDS = {
 'a','ao','aos','as','com','da','das','de','do','dos','e','em','entre','na','nas','no','nos','o','os','ou','para','pela','pelas','pelo','pelos','por','sem','um','uma','uns','umas',
 'a','an','and','are','as','at','be','but','by','for','from','how','in','into','is','it','no','of','on','or','such','the','to','ux','ui','hci','ihc','concept','concepts','was','were','what','when','while','with','without','versus','vs'
}
def norm(v):
 folded=unicodedata.normalize('NFKD',str(v).casefold())
 plain=''.join(char for char in folded if not unicodedata.combining(char))
 return re.sub(r'[^\w]+',' ',plain,flags=re.UNICODE).strip()
def tokens(v):
 return [part for part in norm(v).split() if len(part)>1 and part not in STOP_WORDS]
def query_tokens_from_unnegated_clauses(query):
 clause_boundaries={'but','however','then','while','whereas','mas','porem','entao','enquanto'}
 negators={'not','never','no','without','nao','nunca','sem','nem','cannot'}
 negator_pairs={('don','t'),('doesn','t'),('didn','t'),('can','t'),('couldn','t'),('won','t'),('wouldn','t'),('shouldn','t'),('mustn','t')}
 tokens_without_uncertain_scope=set()
 negator_tokens={word for pair in negator_pairs for word in pair} | negators
 for segment in re.split(r'[;.!?\n]+',str(query)):
  clause=[]
  for word in norm(segment).split():
   if word in clause_boundaries:
    if not (set(clause) & negator_tokens) and not any(tuple(clause[index:index+2]) in negator_pairs for index in range(max(0,len(clause)-1))):
     tokens_without_uncertain_scope.update(word for word in clause if len(word)>1 and word not in STOP_WORDS)
    clause=[]
   else:
    clause.append(word)
  if not (set(clause) & negator_tokens) and not any(tuple(clause[index:index+2]) in negator_pairs for index in range(max(0,len(clause)-1))):
   tokens_without_uncertain_scope.update(word for word in clause if len(word)>1 and word not in STOP_WORDS)
 return tokens_without_uncertain_scope
def load_graph(path=TAXONOMY):
 t=json.loads(path.read_text(encoding='utf-8')); nodes={}; docs={}
 for c in t['concepts']:
  nodes[c['id']]={**c,'node_kind':'concept'}; docs[c['canonical_ref']]={'id':'DOC:'+c['canonical_ref'],'type':'document','title':c['canonical_ref'],'canonical_ref':c['canonical_ref'],'domain':c['domain'],'node_kind':'document'}
 for n in t.get('graph_nodes',[]): nodes[n['id']]={**n,'node_kind':'graph'}
 for s in t.get('source_catalog',[]): nodes[s['id']]={**s,'type':'source','node_kind':'source'}
 nodes.update({x['id']:x for x in docs.values()}); rels={r['type']:r for r in t['graph_relation_types']}; edges=[]
 for c in t['concepts']:
  edges += [{'from':c['id'],'to':sid,'type':'SUPPORTED_BY','context':'Inherited from canonical source_ids.','source_ids':[sid],'generated':True} for sid in c.get('source_ids',[])]
  edges.append({'from':c['id'],'to':'DOC:'+c['canonical_ref'],'type':'DOCUMENTED_IN','context':'Inherited from canonical_ref.','source_ids':[],'generated':True})
 for n in t.get('graph_nodes',[]):
  edges += [{'from':n['id'],'to':sid,'type':'SUPPORTED_BY','context':'Inherited from graph node source_ids.','source_ids':[sid],'generated':True} for sid in n.get('source_ids',[])]
  edges.append({'from':n['id'],'to':'DOC:'+n['canonical_ref'],'type':'DOCUMENTED_IN','context':'Inherited from canonical_ref.','source_ids':[],'generated':True})
 edges += [{**e,'generated':False} for e in t.get('graph_edges',[])]
 return {'schema_version':t['graph_schema_version'],'taxonomy_schema_version':t['schema_version'],'nodes':nodes,'edges':edges,'relation_types':rels,'taxonomy':t}
def score(n,q):
 query=norm(q); qtokens=set(tokens(q)); title=norm(n.get('title','')); aliases=[norm(a) for a in n.get('aliases',[])]; ident=norm(n['id'])
 if not query:return 0
 if query==ident:return 100
 # Very short exact aliases are often overloaded across UX domains. Keep
 # them retrievable, but do not let a generic query outrank contextual matches.
 query_words=query.split()
 short_query=len(query_words)==1 and len(query_words[0])<=7
 if query in aliases:
  if query=='bulk actions' or query=='acoes em massa':return 60
  # This historical alias is directly scoped by the evaluation reference;
  # unlike generic aliases such as "grid", it denotes an evaluation concern.
  if query=='foco' and n.get('id')=='UXI-FND-EVALUATION':return 72
  return 60 if short_query and len(query_words)==1 else 98
 if query==title:return 96
 if n.get('type')=='problem':
  distinctive=set(tokens(title+' '+' '.join(aliases)))-{'search','results','result','busca','resultado','resultados','response','resposta','respostas'}
  if not qtokens & distinctive:return 0
 surfaces=[title,*aliases]
 for surface in surfaces:
  surface_words=surface.split()
  if len(surface_words)>1 and any(query_words[i:i+len(surface_words)]==surface_words for i in range(len(query_words)-len(surface_words)+1)):
   # A generic action can occur in many component families; keep the alias
   # as a candidate but do not treat it as proof of a specific inbox context.
   if surface in {'bulk actions','acoes em massa'} and not qtokens & set(tokens(title)):return 72
   return 76 if short_query and len(surface_words)==1 else 88
  if len(surface_words)==1 and query_words==surface_words:return 88
 # A multiword alias such as "no results" must not become the generic
 # single-word alias "results" merely because stop words were discarded.
 single_alias_terms={term for alias in aliases if len(alias.split())==1 for term in tokens(alias)}
 if qtokens & single_alias_terms:
  matching=set(tokens(title+' '+' '.join(aliases))) & qtokens
  return min(60 if short_query and len(query_words)==1 else 87,72+5*max(0,len(matching)-1))
 if not qtokens:return 0
 title_tokens=set(tokens(title)); alias_tokens=set(token for alias in aliases for token in tokens(alias)); definition_tokens=set(tokens(n.get('definition','')))
 # A decision matrix needs a concrete match to one of its choices; generic
 # words in its definition alone can otherwise route unrelated comparisons.
 if n.get('type')=='decision' and not qtokens & ((title_tokens|alias_tokens)-{'data','accessibility','design','system','ui','selection','choice'}):return 0
 signals=[]; weighted=0.0; total=0.0
 for token in qtokens:
  weight=3.0 if token in title_tokens else 2.5 if token in alias_tokens else 1.0 if token in definition_tokens else 0.0
  total += 3.0
  weighted += weight
  if weight:signals.append(token)
 coverage=weighted/max(min(total,18.0),1)
 if not signals or coverage<0.20:return 0
 return min(84,int(30+coverage*55+min(len(signals),4)*2))
def condition_is_evidenced(node,q,scope_node=None):
 if not q:return False
 return bool(condition_evidence(node,q,scope_node))
def condition_evidence(node,q,scope_node=None):
 if not q or norm(q)==norm(node.get('id','')):return []
 if node.get('id')!='UXI-COND-DESTRUCTIVE-ACTION':
  return [norm(node.get('title',''))] if score(node,q)>=65 else []
 clause_boundaries={'and','but','however','then','while','whereas','or','yet','mas','porem','entao','enquanto','ou'}
 words=[]; clause_ids=[]; clause_id=0
 for segment in re.split(r'[,;.!?\n]+',str(q)):
  for word in norm(segment).split():
   if word in clause_boundaries:
    words.append(word); clause_ids.append(clause_id); clause_id+=1
   else:
    words.append(word); clause_ids.append(clause_id)
  clause_id+=1
 destructive={'delete','deletes','deleted','deleting','deletion','remove','removes','removed','removing','erase','erases','erased','erasing','destroy','destructive','apagar','apague','apagando','apagou','excluir','exclui','excluindo','exclusao','exclusoes','deletar','deletando','remover','remocao','destrutivo','destrutiva'}
 scale={'bulk','many','multiple','hundreds','mass','batch','lote','massa','centenas','muitos','muitas','varios','varias'}
 recovery={'undo','recover','recovery','reversible','rollback','restore','desfazer','recuperacao','reversivel','restaurar'}
 negators={'not','never','no','without','nao','nunca','sem'}
 negator_pairs={('don','t'),('doesn','t'),('didn','t'),('can','t'),('couldn','t'),('won','t'),('wouldn','t'),('shouldn','t'),('mustn','t')}
 def affirmed_positions(terms):
  found=[]
  for index,word in enumerate(words):
   if word not in terms:continue
   previous=[item for offset,item in enumerate(words[:index]) if clause_ids[offset]==clause_ids[index]][-8:]
   negated=any(item in negators for item in previous) or any(tuple(previous[offset:offset+2]) in negator_pairs for offset in range(max(0,len(previous)-1)))
   if 'not' in previous and 'only' in previous[previous.index('not')+1:]:negated=False
   if not negated:found.append(index)
  return found
 def affirmed_terms(terms):
  return [words[index] for index in affirmed_positions(terms)]
 affirmed_destructive_positions=affirmed_positions(destructive)
 if scope_node=='UXI-PAT-INBOX':
  message_terms={'message','messages','email','emails','thread','threads','mensagem','mensagens','conversa','conversas'}
  message_clauses={clause_ids[index] for index,word in enumerate(words) if word in message_terms}
  affirmed_destructive_positions=[index for index in affirmed_destructive_positions if clause_ids[index] in message_clauses]
 affirmed_destructive=[words[index] for index in affirmed_destructive_positions]
 if affirmed_destructive:
  bounded={'single','one','individual','individually','separately','separate','um','uma','unico','unica','individualmente','separadamente'}
  bounded_phrases=('one at a time','one by one','um de cada vez','uma de cada vez','um por vez','uma por vez')
  bounded_destructive=[]
  for index in affirmed_destructive_positions:
   word=words[index]
   clause_words=[item for offset,item in enumerate(words) if clause_ids[offset]==clause_ids[index]]
   clause_text=' '.join(clause_words)
   bounded_scope=bool(set(clause_words)&bounded) and (any(phrase in clause_text for phrase in bounded_phrases) or bool(set(clause_words)&{'individually','individualmente','separately','separadamente'}))
   if not bounded_scope:bounded_destructive.append(word)
  high_recovery={'permanent','permanently','permanente','permanentemente','irreversible','irreversibly','irreversivel','irreversivelmente','undo','recover','recovery','rollback','restore','desfazer','recuperacao','restaurar'}
  destructive_clauses={clause_ids[index] for index in affirmed_destructive_positions}
  explicit_high_recovery=any(clause_ids[index] in destructive_clauses for index in affirmed_positions(high_recovery))
  if bounded_destructive or explicit_high_recovery:return affirmed_destructive
  return []
 if set(words)&destructive and not affirmed_destructive:
  return []
 affirmed_scale=affirmed_terms(scale); affirmed_recovery=affirmed_terms(recovery)
 return sorted(set(affirmed_scale+affirmed_recovery)) if affirmed_scale and affirmed_recovery else []
def search(g,query='',concept=None,domain=None,types=None,component_type=None,intent=None,relations=None,depth=1,max_results=10,max_docs=4,budget_chars=12000):
 if not 0<=depth<=3: raise ValueError('depth must be 0..3')
 if not 1<=max_results<=20 or not 0<=max_docs<=8: raise ValueError('result limits out of range')
 if not 500<=budget_chars<=50000:raise ValueError('budget-chars must be 500..50000')
 seeds=[]
 if concept:
  if concept not in g['nodes']:raise ValueError(f'unknown concept: {concept}')
  seeds=[concept]
 elif intent:
  if intent in g['nodes'] and g['nodes'][intent]['type']=='intent':
   seeds=[e['from'] for e in g['edges'] if e['type']=='SUPPORTS_INTENT' and e['to']==intent]+[intent]
  else:
   matched,_=resolve(g,intent) if 'resolve' in globals() else (None,[])
   if matched and matched.get('type')=='intent':
    seeds=[e['from'] for e in g['edges'] if e['type']=='SUPPORTS_INTENT' and e['to']==matched['id']]+[matched['id']]
   else:
    ranked=sorted(((score(n,intent),i) for i,n in g['nodes'].items() if n.get('type')=='intent'),key=lambda x:(-x[0],x[1]));seeds=[i for value,i in ranked if value>=60]
 else:
  ranked=sorted(((score(n,query),i) for i,n in g['nodes'].items() if n['type'] not in {'source','document'}),key=lambda x:(-x[0],x[1])); seeds=[i for s,i in ranked if s>=40 and (g['nodes'][i]['type']!='problem' or s>=50)][:12]
 if not seeds:return {'query':query,'results':[],'recommended_references':[],'ambiguous_candidates':[],'critical_contraindications':[],'conditional_guidance':[],'truncated_references':[],'reference_status':[],'remaining_budget_chars':budget_chars,'notes':['No matching concepts. This graph contains no evidence for the query. Try a canonical ID/alias or use INDEX.md.']}
 allowed=set(relations or []); best={}; queue=deque()
 seed_scores={i:max(score(g['nodes'][i],query),85 if concept or intent else 0) for i in seeds}
 for i in seeds: queue.append((i,0,seed_scores[i],[i],[]))
 while queue:
  i,d,s,path,ep=queue.popleft()
  old=best.get(i)
  if old and (old[0]>s or old[0]==s and old[1]<=d):continue
  best[i]=(s,d,path,ep)
  if d>=depth:continue
  for e in sorted(g['edges'],key=lambda x:(x['type'],x['from'],x['to'])):
   if allowed and e['type'] not in allowed:continue
   other=e['to'] if e['from']==i else e['from'] if e['to']==i else None
   if not other or other in path or g['nodes'][other]['type'] in {'source','document'}:continue
   w=g['relation_types'][e['type']]['weight']; next_score=s-int(20*(1-w))
   # Context reached only through a relation remains available but should not
   # outrank a concept that independently matches several query terms.
   if query and not score(g['nodes'][other],query):next_score-=20
   # A pattern may address many problems; following SOLVES toward a problem
   # must not make an unmentioned problem outrank the user's explicit goal.
   if query and e['type']=='SOLVES' and e['from']==i and g['nodes'][other]['type']=='problem':
    direct=score(g['nodes'][other],query)
    if direct<50:continue
   # A component can host many unrelated techniques; reverse applicability
   # does not by itself make each technique relevant to the user's request.
   if query and e['type']=='APPLIES_TO' and e['to']==i and score(g['nodes'][other],query)<40:continue
   if next_score>0:queue.append((other,d+1,next_score,path+[other],ep+[e]))
 results=[]; explicit_seed=bool(concept or intent)
 for i,(s,d,path,ep) in best.items():
  n=g['nodes'][i]
  if n['type'] in {'source','document'} or domain and n.get('domain')!=domain or types and n['type'] not in types:continue
  if component_type and norm(component_type) not in norm(n.get('title','')+' '+' '.join(n.get('aliases',[]))):continue
  refs=[]
  for pid in path:
   ref=g['nodes'][pid].get('canonical_ref')
   if ref and ref not in refs:refs.append(ref)
  relations_path=[]
  for j,e in enumerate(ep):
   prev=path[j]; nxt=path[j+1]
   relations_path.append({'from':e['from'],'type':e['type'],'to':e['to'],'context':e.get('context',''),'source_ids':e.get('source_ids',[]),'origin':e.get('origin','generated'),'editorial_status':e.get('editorial_status','generated'),'reviewed':e.get('reviewed'),'traversed_from':prev,'traversed_to':nxt,'against_direction':e['from']!=prev})
  evidence=[]
  for sid in n.get('source_ids',[]):
   src=g['nodes'].get(sid,{})
   evidence.append({'id':sid,'type':src.get('evidence_type'),'title':src.get('title'),'scope_limitations':src.get('scope_limitations')})
  query_terms=set(tokens(query)); title_terms=set(tokens(n.get('title',''))); definition_terms=set(tokens(n.get('definition','')))
  alias_evidence=[{'alias':alias,'matched_terms':sorted(query_terms & set(tokens(alias)))} for alias in n.get('aliases',[]) if query_terms & set(tokens(alias))]
  matched_terms=query_terms & (title_terms | set(token for alias in n.get('aliases',[]) for token in tokens(alias)) | definition_terms)
  retrieval_basis='explicit_seed' if explicit_seed and d==0 else 'direct_match' if d==0 else 'graph_traversal'
  results.append({'id':i,'type':n['type'],'title':n['title'],'definition':n.get('definition',''),'score':s,'matched_terms':sorted(matched_terms),'match_evidence':{'title_terms':sorted(query_terms & title_terms),'alias_matches':alias_evidence,'definition_terms':sorted(query_terms & definition_terms),'interpretation':'lexical_matches_only','retrieval_basis':retrieval_basis},'depth':d,'node_path':path,'path':relations_path,'references':refs,'source_ids':n.get('source_ids',[]),'evidence':evidence,'aliases':n.get('aliases',[])})
 results.sort(key=lambda x:(-x['score'],x['depth'],x['id'])); ranked_results=results; results=ranked_results[:max_results]; tally={}; weak_refs=set()
 # Rank canonical documents from every eligible candidate before applying the
 # display cap. A small result limit should not hide relevant references.
 for r in ranked_results:
  ref=g['nodes'][r['id']].get('canonical_ref')
  # Directly matched decision or component routes can score below 60 when a
  # query uses several generic terms. Keep those references eligible, while
  # retaining the stronger threshold for other candidates to limit noise.
  match=r.get('match_evidence',{})
  directly_matched_terms=set(match.get('title_terms',[])) | set(match.get('definition_terms',[]))
  directly_matched_terms.update(term for alias in match.get('alias_matches',[]) for term in alias.get('matched_terms',[]))
  has_unnegated_direct_match=bool(directly_matched_terms & query_tokens_from_unnegated_clauses(query))
  is_low_scoring_route=r['score']>=40 and r['depth']==0 and r['type'] in {'decision','component'} and has_unnegated_direct_match
  if ref and (r['score']>=60 or is_low_scoring_route or not tally):
   rank=(r['score'], -r['depth'])
   tally[ref]=max(tally.get(ref,(-1,-4)),rank)
  elif ref:weak_refs.add(ref)
 docs=[]; remaining=budget_chars; truncated=[]; reference_status=[]
 ranked_references=sorted(tally.items(),key=lambda x:(-x[1][0],-x[1][1],x[0]))
 valid_references=[]
 for ref,rank in ranked_references:
  path=(HERE/'references'/ref).resolve(); base=(HERE/'references').resolve()
  try:path.relative_to(base)
  except ValueError:
   reference_status.append({'path':ref,'status':'invalid_path'});continue
  if path.suffix.lower()!='.md' or not path.is_file():
   reference_status.append({'path':ref,'status':'missing_or_invalid_file'});continue
  valid_references.append((ref,rank,path))
 eligible_references=valid_references[:max_docs]
 for index,(ref,_,path) in enumerate(eligible_references):
  raw=path.read_text(encoding='utf-8'); size=len(raw)
  allowance=remaining//(len(eligible_references)-index)
  if size>allowance:
   if allowance>0:
    docs.append({'path':ref,'reading_cost_words':len(raw.split()),'excerpt':raw[:allowance],'truncated':True,'why':'Canonical reference truncated to share the remaining character budget; read the full file for complete guidance.'})
    reference_status.append({'path':ref,'status':'truncated_by_budget'});truncated.append(ref);remaining-=allowance
   else:
    reference_status.append({'path':ref,'status':'omitted_by_budget'});truncated.append(ref)
   continue
  docs.append({'path':ref,'reading_cost_words':len(raw.split()),'excerpt':raw,'truncated':False,'why':'Canonical reference for a high-ranked result.'});remaining-=size
  reference_status.append({'path':ref,'status':'included'})
 for ref,_,_ in valid_references[max_docs:]:
  reference_status.append({'path':ref,'status':'omitted_by_max_docs'})
  truncated.append(ref)
 # Always recover critical contraindications when they match the query concepts.
 critical=[]; conditional_guidance=[]
 # Keep safety constraints independent of presentation filters and max_results:
 # a relevant traversed pattern may be absent from the displayed result list.
 inbox_context_terms={'inbox','message','messages','email','emails','thread','threads','triage','caixa','entrada','mensagem','mensagens','conversa','conversas'}
 for e in g['edges']:
  if e['type']!='AVOID_WHEN':continue
  condition_ids=[node_id for node_id in (e['from'],e['to']) if g['nodes'].get(node_id,{}).get('type')=='condition']
  relevant=any(best.get(node_id,(0,))[0]>=45 for node_id in (e['from'],e['to']))
  if e['from']=='UXI-PAT-INBOX' and query:
   intent_context=any(g['nodes'].get(node_id,{}).get('type')=='intent' and score(g['nodes'][node_id],query)>=85 for node_id in seed_scores)
   source=g['nodes'][e['from']]
   related_component_context=any(node.get('type')=='component' and node.get('canonical_ref')==source.get('canonical_ref') and best.get(node_id,(0,))[0]>=45 for node_id,node in g['nodes'].items())
   condition_node=g['nodes'][e['to']] if g['nodes'].get(e['to'],{}).get('type')=='condition' else g['nodes'][e['from']]
   direct_pattern_alias=norm(query) in [norm(alias) for alias in source.get('aliases',[])]
   object_terms=set(tokens(query)) & inbox_context_terms
   non_message_object_terms={'folder','folders','directory','directories','carpeta','carpetas','label','labels','etiqueta','etiquetas'}
   explicit_message_terms={'message','messages','email','emails','thread','threads','mensagem','mensagens','conversa','conversas'}
   names_messages=bool(set(tokens(query)) & explicit_message_terms)
   message_context=bool(object_terms) and (not (set(tokens(query)) & non_message_object_terms) or names_messages)
   direct_condition_query=score(condition_node,query)>=65
   relevant=(relevant or related_component_context) and (message_context or intent_context or direct_pattern_alias or direct_condition_query)
  if not relevant:continue
  item={'from':e['from'],'to':e['to'],'type':e['type'],'context':e['context'],'source_ids':e['source_ids']}
  scope_node=next((node_id for node_id in (e['from'],e['to']) if g['nodes'].get(node_id,{}).get('type')=='pattern'),None)
  if condition_ids and any(condition_is_evidenced(g['nodes'][node_id],query,scope_node) for node_id in condition_ids):
   evidence=next(condition_evidence(g['nodes'][node_id],query,scope_node) for node_id in condition_ids if condition_evidence(g['nodes'][node_id],query,scope_node))
   scope_note='Applicability is supported only for the action represented by the matched evidence. Other co-mentioned actions were not evaluated.'
   critical.append({**item,'condition_status':'supported_by_query','condition_evidence':evidence,'condition_scope_note':scope_note})
  elif condition_ids:
   conditional_guidance.append({**item,'condition_status':'not_established_by_query'})
  else:critical.append(item)
 exact_matches=[]
 if query:
  normalized_query=norm(query)
  exact_matches=[{'id':n['id'],'title':n['title'],'type':n['type']} for n in g['nodes'].values() if n['type'] not in {'source','document'} and (normalized_query==norm(n.get('title','')) or normalized_query in [norm(alias) for alias in n.get('aliases',[])])]
  if len(exact_matches)<=1 and len(tokens(query))==1:
   lexical_candidates=sorted(((score(n,query),i,n) for i,n in g['nodes'].items() if n['type'] not in {'source','document'}),key=lambda item:(-item[0],item[1]))
   lexical_candidates=[item for item in lexical_candidates if item[0]>=60]
   if len(lexical_candidates)>1 and lexical_candidates[0][0]==lexical_candidates[1][0]:
    top_score=lexical_candidates[0][0]
    exact_matches=[{'id':node_id,'title':node['title'],'type':node['type']} for value,node_id,node in lexical_candidates if value>=max(60,top_score-20)]
 weak_only=sorted(weak_refs-set(tally))
 for ref in weak_only:reference_status.append({'path':ref,'status':'lower_ranked_candidate'})
 notes=['Ranking is a deterministic lexical/traversal heuristic, not a probability.','Legacy related_ids remain intact and are excluded from graph traversal.','Use INDEX.md for direct Markdown fallback; reference_status distinguishes budget truncation, budget omission, max_docs omission, invalid paths/files, and lower-ranked candidates.']
 if len(exact_matches)>1:notes.insert(0,'Ambiguous exact or tied short query. Candidates are shown below; refine by type, domain, or stable ID.')
 return {'query':query,'results':results,'ambiguous_candidates':exact_matches if len(exact_matches)>1 else [],'critical_contraindications':critical,'conditional_guidance':conditional_guidance,'recommended_references':docs,'truncated_references':list(dict.fromkeys(truncated)),'reference_status':reference_status,'remaining_budget_chars':remaining,'notes':notes}
def markdown(d):
 o=['# Graph search results','','Query: '+(d['query'] or '(seeded)'), '','## Concepts']
 for r in d['results']:
  o += ['',f"- **{r['title']}** (`{r['id']}`, {r['type']}, score {r['score']})"]
  match=r.get('match_evidence',{})
  if match:
   details=[]
   if match.get('title_terms'):details.append('title: '+', '.join(match['title_terms']))
   if match.get('alias_matches'):details.append('aliases: '+', '.join(item['alias'] for item in match['alias_matches']))
   if match.get('definition_terms'):details.append('definition: '+', '.join(match['definition_terms']))
   o.append('  - Query evidence ('+match.get('retrieval_basis','unknown')+'; lexical matches only): '+('; '.join(details) if details else 'no direct lexical match; see relation path.'))
  for e in r['path']:o.append(f"  - Path: `{e['from']}` -{e['type']}-> `{e['to']}`: {e['context']}")
 if d.get('ambiguous_candidates'):
  o+=['','## Ambiguous query']
  o += [f"- **{item['title']}** (`{item['id']}`, {item['type']})" for item in d['ambiguous_candidates']]
 if d.get('critical_contraindications'):
  o+=['','## Critical contraindications']
  for item in d['critical_contraindications']:
   o.append(f"- `{item['from']}` -{item['type']}-> `{item['to']}`: {item['context']}")
   if item.get('condition_evidence'):o.append('  - Query evidence: '+', '.join(item['condition_evidence']))
   if item.get('condition_scope_note'):o.append('  - Scope: '+item['condition_scope_note'])
   if item.get('source_ids'):o.append('  - Sources: '+', '.join(f"`{source_id}`" for source_id in item['source_ids']))
 if d.get('conditional_guidance'):
  o+=['','## Conditional guidance (condition not established)']
  for item in d['conditional_guidance']:
   o.append(f"- The condition was not established by this query. `{item['from']}` -{item['type']}-> `{item['to']}`: {item['context']}")
 o+=['','## Recommended references']
 o += [f"- `{x['path']}` (~{x['reading_cost_words']} words): {x['why']}" for x in d['recommended_references']]
 if d.get('truncated_references'):
  o+=['','## References omitted or truncated by limits']
  statuses={item['path']:item['status'] for item in d.get('reference_status',[])}
  o += [f"- `{path}` ({statuses.get(path, 'omitted or truncated')})" for path in d['truncated_references']]
  o.append(f"- Remaining character budget: {d.get('remaining_budget_chars', 0)}")
 o+=['','## Notes']+['- '+x for x in d['notes']];return '\n'.join(o)+'\n'
def safe_reference_path(reference):
 base=(HERE/'references').resolve(); path=(base/str(reference)).resolve()
 try:path.relative_to(base)
 except ValueError:return None
 return path if path.suffix.lower()=='.md' and path.is_file() else None
def artifact_contents(g):
 payload={'schema_version':g['schema_version'],'taxonomy_schema_version':g['taxonomy_schema_version'],'nodes':list(g['nodes'].values()),'edges':g['edges'],'relation_types':list(g['relation_types'].values())}
 ids,edges=view(g,depth=0,limit=200); ids=[node_id for node_id in ids if g['nodes'][node_id]['type'] not in {'source','document'}]; visible=set(ids); lines=['flowchart LR']
 for node_id in ids:
  title=g['nodes'][node_id].get('title',node_id); label=title.replace('\\','\\\\').replace('"',"'").replace('\n',' ')
  lines.append(f'  {json.dumps(node_id)}["{label}"]')
 for edge in edges:
  if edge['type'] in {'SUPPORTED_BY','DOCUMENTED_IN'} or edge['from'] not in visible or edge['to'] not in visible:continue
  relation=g['relation_types'].get(edge['type'],{}); arrow='-->' if relation.get('direction')!='symmetric' else '<-->'
  lines.append(f'  {json.dumps(edge["from"])} {arrow}|{edge["type"]}| {json.dumps(edge["to"])}')
 return json.dumps(payload,ensure_ascii=False,indent=2)+'\n','\n'.join(lines)+'\n'
def view(g,domain=None,types=None,relations=None,depth=1,limit=100):
 # Grow from every graph node for global snapshots. Depth zero honors the
 # requested node filter directly, avoiding accidental all-node expansion.
 if relations and not domain and not types:
  seeds={endpoint for edge in g['edges'] if edge['type'] in relations for endpoint in (edge['from'],edge['to'])}
 else:
  seeds={i for i,n in g['nodes'].items() if n['type'] not in {'source','document'} and (not domain or n.get('domain')==domain) and (not types or n['type'] in types)}
 if depth==0:depth=0
 allowed=set(); frontier=seeds
 for level in range(depth+1):
  allowed|=frontier; nxt=set()
  if level==depth:break
  for e in g['edges']:
   if relations and e['type'] not in relations:continue
   if e['from'] in frontier:nxt.add(e['to'])
   if e['to'] in frontier:nxt.add(e['from'])
  frontier=nxt-allowed
 candidates={i for i in allowed if i in g['nodes'] and (not domain or g['nodes'][i].get('domain')==domain) and (not types or g['nodes'][i]['type'] in types)}
 if relations:
  eligible=[e for e in g['edges'] if e['type'] in relations and e['from'] in allowed and e['to'] in allowed]
  linked={e['from'] for e in eligible}|{e['to'] for e in eligible}
  candidates={i for i in candidates if i in linked}
  # Add relation endpoints outside the domain/type filter only when needed so
  # the selected edge remains interpretable as an intact directed statement.
  for e in eligible:
   if e['from'] in candidates:candidates.add(e['to'])
   if e['to'] in candidates:candidates.add(e['from'])
 ids=sorted(candidates)[:limit]; keep=set(ids)
 edges=[e for e in g['edges'] if e['from'] in keep and e['to'] in keep and (not relations or e['type'] in relations)]
 return ids,edges

def analyze(g):
 degree=Counter()
 authored_degree=Counter()
 for e in g['edges']:
  degree[e['from']]+=1;degree[e['to']]+=1
  if not e['generated']:authored_degree[e['from']]+=1;authored_degree[e['to']]+=1
 typed=[e for e in g['edges'] if not e['generated']]; counts=Counter(e['type'] for e in g['edges'])
 content_nodes=[n['id'] for n in g['nodes'].values() if n.get('node_kind') in {'concept','graph'}]
 return {'nodes':len(g['nodes']),'edges':len(g['edges']),'authored_edges':len(typed),'generated_edges':len(g['edges'])-len(typed),'relation_counts':dict(sorted(counts.items())),'isolated_content_nodes':[node_id for node_id in content_nodes if not degree[node_id]],'content_nodes_without_authored_edges':[node_id for node_id in content_nodes if not authored_degree[node_id]],'generic_related_to_share':round(counts['RELATED_TO']/max(1,len(typed)),4),'legacy_related_ids_excluded':sum(len(c.get('related_ids',[])) for c in g['taxonomy']['concepts'])}
def resolve(g,query):
 if query in g['nodes']:return g['nodes'][query],[]
 q=norm(query); candidates=[]
 for n in g['nodes'].values():
  if n['type'] in {'document','source'}:continue
  title=norm(n.get('title','')); aliases=[norm(a) for a in n.get('aliases',[])]
  rank=100 if q==title else 95 if q in aliases else 80 if title.startswith(q) else 70 if any(a.startswith(q) for a in aliases) else 0
  if rank:candidates.append((rank,n['id'],n))
 if not candidates:return None,[]
 top=max(x[0] for x in candidates); winners=sorted((n for r,_,n in candidates if r==top),key=lambda n:n['id'])
 if len(winners)>1:return None,[{'id':n['id'],'type':n['type'],'title':n['title']} for n in winners]
 return winners[0],[]
def explain(g, query, max_chars=5000):
 node, ambiguous=resolve(g,query)
 if ambiguous:return {'status':'ambiguous','query':query,'candidates':ambiguous,'message':'Query has multiple equally specific candidates. Use a stable ID or more specific alias.'}
 if node is None:return {'status':'not_found','query':query,'message':'No matching concept. This graph contains no evidence for the requested concept.'}
 result=search(g,concept=node['id'],depth=1,max_results=12,max_docs=8,budget_chars=max_chars)
 incoming=[]; outgoing=[]
 for e in g['edges']:
  if e['to']==node['id'] or e['from']==node['id']:
   other=e['from'] if e['to']==node['id'] else e['to']; n=g['nodes'].get(other,{})
   item={'type':e['type'],'from':e['from'],'to':e['to'],'context':e.get('context',''),'source_ids':e.get('source_ids',[]),'generated':e.get('generated',False),'origin':e.get('origin','generated'),'editorial_status':e.get('editorial_status','generated'),'reviewed':e.get('reviewed'),'other_title':n.get('title',other)}
   (incoming if e['to']==node['id'] else outgoing).append(item)
 return {'status':'ok','concept':{'id':node['id'],'type':node['type'],'title':node.get('title'),'definition':node.get('definition',''),'canonical_ref':node.get('canonical_ref'),'aliases':node.get('aliases',[]),'source_ids':node.get('source_ids',[]),'evidence':next((r['evidence'] for r in result['results'] if r['id']==node['id']),[])},'incoming':incoming,'outgoing':outgoing,'references':result['recommended_references'],'critical_contraindications':result['critical_contraindications'],'notes':result['notes']}

def path_query(g,source,target,max_hops=6):
 a,aa=resolve(g,source);b,bb=resolve(g,target)
 if aa or bb:return {'status':'ambiguous','source_candidates':aa,'target_candidates':bb}
 if not a or not b:return {'status':'not_found','message':'No path: at least one endpoint has no exact, alias, or prefix match.'}
 if a['id']==b['id']:return {'status':'same_node','message':'Both endpoints resolve to the same concept.'}
 def neighbors(cur):
  found=[]
  for edge in g['edges']:
   relation=g['relation_types'].get(edge['type'],{})
   if edge['from']==cur:
    found.append((edge['to'],edge,False))
   elif edge['to']==cur and relation.get('direction')=='symmetric':
    found.append((edge['from'],edge,True))
  return sorted(found,key=lambda item:(item[1]['type'],item[0],item[2]))
 def serialize_step(cur,nxt,e,reverse):
  return {'from':e['from'],'to':e['to'],'type':e['type'],'context':e.get('context',''),'source_ids':e.get('source_ids',[]),'generated':e.get('generated',False),'origin':e.get('origin','generated'),'editorial_status':e.get('editorial_status','generated'),'reviewed':e.get('reviewed'),'traversed_from':cur,'traversed_to':nxt,'against_direction':reverse}
 def bfs():
  q=deque([(a['id'],[])]); seen={a['id']}
  while q:
   cur,steps=q.popleft()
   if len(steps)>=max_hops:continue
   for nxt,e,reverse in neighbors(cur):
    if g['nodes'].get(nxt,{}).get('type') in {'source','document'} or nxt in seen:continue
    step=serialize_step(cur,nxt,e,reverse)
    if nxt==b['id']:return steps+[step]
    seen.add(nxt);q.append((nxt,steps+[step]))
  return None
 shortest=bfs()
 if not shortest:return {'status':'no_path','source':a['id'],'target':b['id'],'message':'No directed evidence path exists. No connection was inferred.'}
 # Among paths up to shortest+2 hops, prefer stronger authored semantics and evidence.
 paths=[]; max_depth=min(max_hops,len(shortest)+2); q=deque([(a['id'],[],{a['id']})])
 while q:
  cur,steps,seen=q.popleft()
  if len(steps)>=max_depth:continue
  for nxt,e,reverse in neighbors(cur):
   if nxt in seen or g['nodes'].get(nxt,{}).get('type') in {'source','document'}:continue
   st=serialize_step(cur,nxt,e,reverse)
   if nxt==b['id']:paths.append(steps+[st])
   else:q.append((nxt,steps+[st],seen|{nxt}))
  if len(paths)>=100:break
 def utility(p):return (sum(2 if not x['generated'] and x['source_ids'] else 1 if not x['generated'] else 0 for x in p),-len(p))
 useful=max(paths,key=lambda p:(utility(p),tuple((x['type'],x['from'],x['to']) for x in p))) if paths else shortest
 return {'status':'ok','source':a['id'],'target':b['id'],'topologically_shortest':shortest,'semantically_preferred':useful,'preferred_is_shortest':useful==shortest,'notes':['Paths follow stored edge direction.','Semantic preference favors authored, source-linked edges, then fewer hops; it is a transparent ranking rule, not a truth probability.']}
def heading_slug(text):
 value=norm(text).replace(' ','-')
 return re.sub(r'-+','-',value).strip('-')
def markdown_headings(lines):
 headings=[]; fence_char=None; fence_size=0; in_frontmatter=bool(lines and lines[0].strip()=='---')
 for index,line in enumerate(lines):
  stripped=line.lstrip()
  if index==0 and in_frontmatter:continue
  if in_frontmatter:
   if stripped=='---':in_frontmatter=False
   continue
  fence=re.match(r'^(`{3,}|~{3,})',stripped)
  if fence:
   marker=fence.group(1)
   if fence_char is None:fence_char=marker[0];fence_size=len(marker)
   elif marker[0]==fence_char and len(marker)>=fence_size:fence_char=None;fence_size=0
   continue
  if fence_char:continue
  match=re.match(r'^(#{1,6})\s+(.+?)\s*#*\s*$',line)
  if match:headings.append((index,len(match.group(1)),match.group(2)))
 return headings
def section(g,query,max_chars=8000,requested_heading=None):
 if not 200<=max_chars<=16000:raise ValueError('max-chars must be 200..16000')
 node,amb=resolve(g,query)
 if amb:return {'status':'ambiguous','candidates':amb}
 if not node:return {'status':'not_found','message':'No matching section concept.'}
 ref=node.get('canonical_ref')
 if not ref:return {'status':'not_found','message':'Concept has no canonical Markdown reference.'}
 path=safe_reference_path(ref)
 if path is None:return {'status':'refused','message':'Canonical Markdown reference is missing or outside the skill references directory.'}
 if path.stat().st_size>2_000_000:return {'status':'refused','message':'Canonical Markdown exceeds the 2 MB section-read limit.'}
 raw=path.read_text(encoding='utf-8'); lines=raw.splitlines(); headings=markdown_headings(lines)
 title=node.get('title',''); aliases=node.get('aliases',[]); qnorm=norm(title)
 if not headings:return {'status':'no_heading','path':ref,'message':'No Markdown heading found; read the canonical reference directly.'}
 selected=[]
 if requested_heading:
  if requested_heading.startswith(f'SEC:{ref}#'):
   requested_id=requested_heading
   selected=[]; slug_counts=Counter()
   for h in headings:
    slug=heading_slug(h[2]);slug_counts[slug]+=1
    candidate=f'SEC:{ref}#{slug}' + (f'-{slug_counts[slug]}' if slug_counts[slug]>1 else '')
    if candidate==requested_id:selected=[h];break
  else:
   requested=norm(requested_heading)
   selected=[h for h in headings if norm(h[2])==requested or heading_slug(h[2])==heading_slug(requested_heading)]
  if not selected:return {'status':'not_found','path':ref,'message':f'Heading {requested_heading!r} was not found.','available_headings':[{'section_id':f"SEC:{ref}#{heading_slug(h[2])}",'heading':h[2],'line':h[0]+1} for h in headings]}
 else:
  query_terms=set(tokens(title+' '+' '.join(aliases)))
  ranked=[]
  for h in headings:
   htitle=norm(h[2]); hterms=set(tokens(htitle))
   exact=htitle==qnorm or any(htitle==norm(alias) for alias in aliases)
   overlap=len(query_terms & hterms)
   score_value=100 if exact else int(60*overlap/max(1,len(query_terms))) if overlap else 0
   if score_value:ranked.append((score_value,h))
  if not ranked:return {'status':'no_heading','path':ref,'message':'No specific Markdown heading matches this concept. Read the canonical reference directly or specify --heading.','available_headings':[{'section_id':f"SEC:{ref}#{heading_slug(h[2])}",'heading':h[2],'line':h[0]+1} for h in headings]}
  best=max(value for value,_ in ranked);selected=[h for value,h in ranked if value==best]
 if len(selected)>1:return {'status':'ambiguous','path':ref,'candidates':[{'section_id':f"SEC:{ref}#{heading_slug(h[2])}",'heading':h[2],'line':h[0]+1} for h in selected],'message':'Several headings match equally. Specify --heading with a full heading title.'}
 start,level,label=selected[0];end=next((i for i,lvl,_ in headings if i>start and lvl<=level),len(lines));body='\n'.join(lines[start:end]).strip();truncated=len(body)>max_chars
 duplicates=[h for h in headings if h[0]<start and heading_slug(h[2])==heading_slug(label)]
 suffix=f'-{len(duplicates)+1}' if duplicates else ''
 section_id=f'SEC:{ref}#{heading_slug(label)}{suffix}'
 return {'status':'ok','section_id':section_id,'path':ref,'heading':label,'start_line':start+1,'end_line':end,'text':body[:max_chars],'truncated':truncated,'message':f"Section {label} at {ref}:{start+1}-{end}." if not truncated else f"Section truncated at {max_chars} characters; read {ref}:{start+1}-{end} for the rest."}
def diagnose(g):
 a=analyze(g); issues=[]; aliases={}
 for n in g['nodes'].values():
  if n['type'] in {'source','document'}:continue
  for al in n.get('aliases',[]):aliases.setdefault(norm(al),[]).append(n['id'])
 for al,ids in aliases.items():
  if len(ids)>1:issues.append({'kind':'ambiguous_alias','alias':al,'concept_ids':sorted(ids),'why':'The alias resolves to multiple concepts.'})
 for e in g['taxonomy'].get('graph_edges',[]):
  if not e.get('context') or not e.get('source_ids') or e.get('origin') not in {'explicit','curated','inferred','ambiguous'} or e.get('editorial_status') not in {'draft','reviewed','deprecated'}:
   issues.append({'kind':'weak_provenance','edge':[e.get('from'),e.get('type'),e.get('to')],'why':'Authored claim lacks context, source traceability, origin, or editorial review status.'})
 for node in [*g['taxonomy'].get('concepts',[]),*g['taxonomy'].get('graph_nodes',[])]:
  ref=node.get('canonical_ref')
  if not ref or not safe_reference_path(ref):issues.append({'kind':'broken_reference','node_id':node.get('id'),'reference':ref,'why':'Canonical reference is absent, outside the references directory, or missing.'})
  for sid in node.get('source_ids',[]):
   if sid not in g['nodes'] or g['nodes'][sid].get('type')!='source':issues.append({'kind':'missing_source','node_id':node.get('id'),'source_id':sid,'why':'Cited source does not exist in the bundled source catalog.'})
 degree=Counter()
 for e in g['edges']:degree[e['from']]+=1;degree[e['to']]+=1
 hubs=[{'id':n['id'],'degree':degree[n['id']],'why':'High degree can dominate broad retrieval and merits relevance review.'} for n in g['nodes'].values() if n['type'] not in {'source','document'} and degree[n['id']]>=12]
 typed_edges=g['taxonomy'].get('graph_edges',[]); alternatives={e['from'] for e in typed_edges if e['type']=='ALTERNATIVE_TO'}|{e['to'] for e in typed_edges if e['type']=='ALTERNATIVE_TO'}; contraindications={e['from'] for e in typed_edges if e['type']=='AVOID_WHEN'}
 patterns=[c for c in g['taxonomy']['concepts'] if c['type']=='pattern']; no_alternative=[c['id'] for c in patterns if c['id'] not in alternatives]; no_contraindication=[c['id'] for c in patterns if c['id'] not in contraindications]
 weak_evidence=[]
 for concept in [*g['taxonomy']['concepts'],*g['taxonomy'].get('graph_nodes',[])]:
  records=[g['nodes'].get(sid,{}) for sid in concept.get('source_ids',[])]
  if records and all(any(term in str(record.get('evidence_type','')).casefold() for term in ('example','format documentation','source repository')) for record in records):weak_evidence.append(concept['id'])
 artifact_path=GENERATED/'knowledge-graph.json';overview_path=GENERATED/'overview.mmd';expected_json,expected_mmd=artifact_contents(g)
 stale=[str(path.relative_to(HERE)) for path,expected in [(artifact_path,expected_json),(overview_path,expected_mmd)] if not path.is_file() or path.read_text(encoding='utf-8')!=expected]
 coverage_gaps=[{'kind':'no_alternative_documented','count':len(no_alternative),'sample_ids':no_alternative[:8],'why':'No ALTERNATIVE_TO edge is curated. This indicates missing graph documentation, not absence of viable alternatives.'},{'kind':'no_contraindication_documented','count':len(no_contraindication),'sample_ids':no_contraindication[:8],'why':'No AVOID_WHEN edge is curated. This indicates missing graph documentation, not that the pattern is safe in every context.'},{'kind':'limited_source_evidence','count':len(weak_evidence),'sample_ids':weak_evidence[:8],'why':'All linked sources are examples, format documentation, or implementation repositories rather than normative or primary empirical evidence.'}]
 return {'summary':a,'high_degree_nodes':sorted(hubs,key=lambda x:(-x['degree'],x['id'])),'issues':issues,'coverage_gaps':coverage_gaps,'generated_artifacts_stale':stale}
def main():
 p=argparse.ArgumentParser(description=__doc__);sub=p.add_subparsers(dest='cmd',required=True);b=sub.add_parser('build');b.add_argument('--check',action='store_true');s=sub.add_parser('search');s.add_argument('--query',default='');s.add_argument('--concept');s.add_argument('--domain');s.add_argument('--type',action='append');s.add_argument('--component-type');s.add_argument('--intent');s.add_argument('--relation',action='append');s.add_argument('--depth',type=int,default=1);s.add_argument('--max-results',type=int,default=10);s.add_argument('--max-docs',type=int,default=4);s.add_argument('--budget-chars',type=int,default=12000);s.add_argument('--format',choices=['markdown','json'],default='markdown')
 ex=sub.add_parser('explain');ex.add_argument('concept');ex.add_argument('--max-chars',type=int,default=5000)
 pa=sub.add_parser('path');pa.add_argument('source');pa.add_argument('target');pa.add_argument('--max-hops',type=int,default=6)
 sec=sub.add_parser('section');sec.add_argument('query');sec.add_argument('--max-chars',type=int,default=8000)
 sec.add_argument('--heading');sub.add_parser('diagnose');v=sub.add_parser('visualize');v.add_argument('--domain');v.add_argument('--node-type',action='append');v.add_argument('--relation',action='append');v.add_argument('--depth',type=int,default=1);v.add_argument('--max-nodes',type=int,default=100);v.add_argument('--format',choices=['mermaid','dot'],default='mermaid');v.add_argument('--output',type=Path);sub.add_parser('analyze');a=p.parse_args();g=load_graph()
 if a.cmd=='build':
  GENERATED.mkdir(parents=True,exist_ok=True);graph_json,overview=artifact_contents(g)
  files={GENERATED/'knowledge-graph.json':graph_json,GENERATED/'overview.mmd':overview};stale=[]
  for path,content in files.items():
   if a.check:
    if not path.is_file() or path.read_text(encoding='utf-8')!=content:stale.append(str(path.relative_to(HERE)))
   else:path.write_text(content,encoding='utf-8')
  if stale:print('Stale or missing generated artifacts: '+', '.join(stale));return 1
  print('Generated artifacts are current.' if a.check else 'Generated graph JSON and Mermaid overview.')
 elif a.cmd=='search':
  d=search(g,a.query,a.concept,a.domain,a.type,a.component_type,a.intent,a.relation,a.depth,a.max_results,a.max_docs,a.budget_chars);print(json.dumps(d,ensure_ascii=False,indent=2) if a.format=='json' else markdown(d))
 elif a.cmd=='explain':print(json.dumps(explain(g,a.concept,a.max_chars),ensure_ascii=False,indent=2))
 elif a.cmd=='path':
  if not 1<=a.max_hops<=12:print('max-hops must be 1..12',file=sys.stderr);return 2
  print(json.dumps(path_query(g,a.source,a.target,a.max_hops),ensure_ascii=False,indent=2))
 elif a.cmd=='section':print(json.dumps(section(g,a.query,a.max_chars,a.heading),ensure_ascii=False,indent=2))
 elif a.cmd=='diagnose':print(json.dumps(diagnose(g),ensure_ascii=False,indent=2))
 elif a.cmd=='visualize':
  if not 0<=a.depth<=3 or not 1<=a.max_nodes<=100:print('depth 0..3 and max-nodes 1..100 required',file=sys.stderr);return 2
  ids,edges=view(g,a.domain,a.node_type,a.relation,a.depth,a.max_nodes);lines=['flowchart LR'] if a.format=='mermaid' else ['digraph UXI {',' rankdir=LR;']
  for i in ids:
   label=g['nodes'][i].get('title',i).replace('"',"'");lines.append(f'  {json.dumps(i)}["{label}"]' if a.format=='mermaid' else f'  "{i}" [label="{label}"];')
  for e in edges:
   if a.format=='mermaid':
    if e['type'] not in {'SUPPORTED_BY','DOCUMENTED_IN'} and e['from'] in ids and e['to'] in ids:
     arrow='-->' if g['relation_types'][e['type']].get('direction')!='symmetric' else '<-->'
     lines.append(f'  {json.dumps(e["from"])} {arrow}|{e["type"]}| {json.dumps(e["to"])}')
   else:
    direction='dir=both, ' if g['relation_types'][e['type']].get('direction')=='symmetric' else ''
    lines.append(f'  "{e["from"]}" -> "{e["to"]}" [{direction}label="{e["type"]}"];')
  if a.format=='dot':lines.append('}')
  result='\n'.join(lines)+'\n';a.output.write_text(result,encoding='utf-8') if a.output else print(result,end='')
 elif a.cmd=='analyze':print(json.dumps(analyze(g),ensure_ascii=False,indent=2))
 return 0
if __name__=='__main__':raise SystemExit(main())
