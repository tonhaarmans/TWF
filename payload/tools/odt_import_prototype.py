"""ODT practice prototype; standard Python only. Not yet integrated in TLF GUI."""
import sys,json,hashlib,html,re
from pathlib import Path
from zipfile import ZipFile
from xml.etree import ElementTree as E
NS={'office':'urn:oasis:names:tc:opendocument:xmlns:office:1.0','text':'urn:oasis:names:tc:opendocument:xmlns:text:1.0','table':'urn:oasis:names:tc:opendocument:xmlns:table:1.0','style':'urn:oasis:names:tc:opendocument:xmlns:style:1.0','fo':'urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0','xlink':'http://www.w3.org/1999/xlink'}
def attr(e,n):
 p,k=n.split(':');return e.get('{'+NS[p]+'}'+k,'')
def local(e):return e.tag.split('}')[-1]
def convert(source,dest):
 with ZipFile(source) as z:
  parser=E.XMLParser(); root=E.fromstring(z.read('content.xml'),parser=parser)
  styles={}
  for f in ['styles.xml','content.xml']:
   for st in E.fromstring(z.read(f)).findall('.//style:style',NS):styles[attr(st,'style:name')]=st
 body=root.find('.//office:text',NS);nodes=[];rels=[];stack=[];warnings=[];count=0
 def inline(e):
  tag=local(e)
  if tag=='s':return ' '*int(attr(e,'text:c') or 1)
  if tag=='tab':return ' '
  if tag=='line-break':return '<br>'
  out=html.escape(e.text or '')+''.join(inline(c)+html.escape(c.tail or '') for c in e)
  if tag=='span':
   st=styles.get(attr(e,'text:style-name'));props=st.find('style:text-properties',NS) if st is not None else None
   if props is not None:
    if attr(props,'fo:font-weight')=='bold':out='<strong>'+out+'</strong>'
    if attr(props,'fo:font-style')=='italic':out='<em>'+out+'</em>'
  if tag=='a':
   href=attr(e,'xlink:href')
   if re.match(r'^(https?://|mailto:)',href):out='<a href="'+html.escape(href,quote=True)+'">'+out+'</a>'
   else:warnings.append('Link requires resolution: '+href)
  return out
 def plain(e):return html.unescape(re.sub('<[^>]+>',' ',inline(e))).strip()
 title=next((plain(e) for e in body if attr(e,'text:style-name')=='Title'),Path(source).stem)
 def node(title,level,index):
  ident='odt-'+hashlib.sha256(f'{index}:{title}'.encode()).hexdigest()[:16]
  n={'id':ident,'title':title,'url':'/' if not nodes else '/section-'+str(index),'home':not nodes,'pageDefined':True,'published':True,'status':'published','content_format':'html','content':'','meta':{'type':'page','status':'published'}}
  while stack and stack[-1][0]>=level:stack.pop()
  if stack:
   rels.append({'from':stack[-1][1]['id'],'to':ident,'type':'child'})
   if level>stack[-1][0]+1:warnings.append('Overgeslagen kopniveau: '+title)
  nodes.append(n);stack.append((level,n));return n
 current=node(title,0,0)
 def block(e):
  nonlocal count
  tag=local(e)
  if tag in ['p','h']:return '<p>'+inline(e)+'</p>\n' if plain(e) else ''
  if tag=='list':return '<ul>'+''.join('<li>'+''.join(block(c) for c in item)+'</li>' for item in e if local(item)=='list-item')+'</ul>'
  if tag=='table':
   count+=1;out='<table><tbody>'
   for row in e.iter('{'+NS['table']+'}table-row'):
    out+='<tr>'
    for cell in row:
     if local(cell)=='table-cell':out+='<td>'+''.join(block(c) for c in cell)+'</td>'
     elif local(cell)=='covered-table-cell':warnings.append('Merged cell requires additional processing')
    out+='</tr>'
   return out+'</tbody></table>\n'
  if tag in ['sequence-decls','soft-page-break']:return ''
  warnings.append('Unsupported block: '+tag);return ''.join(block(c) for c in e)
 for index,e in enumerate(body,1):
  if attr(e,'text:style-name')=='Title':continue
  if local(e)=='h':current=node(plain(e),int(attr(e,'text:outline-level') or 1),index)
  else:current['content']+=block(e)
 dest=Path(dest);dest.mkdir(parents=True,exist_ok=True)
 graph={'schemaVersion':'1.0','nodes':nodes,'relations':rels}
 (dest/'graph.json').write_text(json.dumps(graph,ensure_ascii=False,indent=2))
 cfg={'schema_version':1,'project_id':dest.name,'name':'TLF Masterplan ODT','theme':'paper','content_mode':'graph','content_source':'graph-json','graph_file':'graph.json','project_type':'document','base_url':'','base_path':'','theme_settings':{},'page_defaults':{'type':'page'},'preview':{'port':8787},'build':{'directory':'build'},'forms':{'enabled':False},'deployment':{'manual_transfer':True}}
 (dest/'project.json').write_text(json.dumps(cfg,indent=2))
 report={'source':Path(source).name,'sha256':hashlib.sha256(Path(source).read_bytes()).hexdigest(),'nodes':len(nodes),'relations':len(rels),'tables':count,'warnings':warnings,'status':'ODT practice prototype; GUI/portable integration pending'}
 (dest/'import-report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2));print(json.dumps(report,ensure_ascii=False))
if __name__=='__main__':convert(sys.argv[1],sys.argv[2])
