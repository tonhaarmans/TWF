"""DOCX proof of concept. Requires python-docx; not the portable TLF importer."""
import json, re, html, hashlib, sys
from pathlib import Path
from docx import Document
from docx.text.paragraph import Paragraph
from docx.table import Table

def inline(p):
    out=''
    for r in p.runs:
        t=html.escape(r.text).replace('\n','<br>')
        if r.bold: t='<strong>'+t+'</strong>'
        if r.italic: t='<em>'+t+'</em>'
        if r.underline: t='<u>'+t+'</u>'
        out+=t
    return out

def convert(source, dest):
    doc=Document(source); dest=Path(dest); dest.mkdir(parents=True,exist_ok=True)
    nodes=[]; relations=[]; stack=[]; warnings=[]; tables=0
    title=next((p.text for p in doc.paragraphs if p.style.name=='Title'),'Document')
    def node(title,level,index):
        ident='doc-'+hashlib.sha256(f'{index}:{title}'.encode()).hexdigest()[:16]
        n={'id':ident,'title':title,'url':'/' if not nodes else '/section-'+str(index),'home':not nodes,'pageDefined':True,'published':True,'status':'published','content_format':'html','content':'','meta':{'type':'page','status':'published'}}
        nodes.append(n)
        while stack and stack[-1][0]>=level: stack.pop()
        if stack: relations.append({'from':stack[-1][1]['id'],'to':ident,'type':'child'})
        stack.append((level,n));return n
    current=node(title,0,0)
    for index,el in enumerate(doc.element.body,1):
        if el.tag.endswith('}p'):
            p=Paragraph(el,doc); style=p.style.name
            if style=='Title': continue
            m=re.match(r'Heading (\d+)',style)
            if m:
                level=int(m[1]);current=node(p.text,level,index)
                if level>stack[-2][0]+1: warnings.append('Overgeslagen kopniveau: '+p.text)
            elif p.text: current['content']+='<p>'+inline(p)+'</p>\n'
            if p._p.xpath('.//w:hyperlink'): warnings.append('Hyperlink vraagt aanvullende verwerking')
            if p._p.xpath('.//w:drawing'): warnings.append('Afbeelding vraagt aanvullende verwerking')
        elif el.tag.endswith('}tbl'):
            tables+=1;t=Table(el,doc)
            current['content']+='<table><tbody>'+''.join('<tr>'+''.join('<td>'+''.join('<p>'+inline(p)+'</p>' for p in c.paragraphs)+'</td>' for c in row.cells)+'</tr>' for row in t.rows)+'</tbody></table>\n'
    graph={'schemaVersion':'1.0','nodes':nodes,'relations':relations}
    (dest/'graph.json').write_text(json.dumps(graph,ensure_ascii=False,indent=2))
    config={'schema_version':1,'project_id':dest.name,'name':'TLF Masterplan Document','theme':'default','content_mode':'graph','content_source':'graph-json','graph_file':'graph.json','project_type':'document','base_url':'','base_path':'','theme_settings':{},'page_defaults':{'type':'page'},'preview':{'port':8787},'build':{'directory':'build'},'forms':{'enabled':False},'deployment':{'manual_transfer':True}}
    (dest/'project.json').write_text(json.dumps(config,indent=2))
    (dest/'content').mkdir(exist_ok=True)
    for n in nodes: (dest/'content'/(n['id']+'.html')).write_text(n['content'])
    report={'source':Path(source).name,'sha256':hashlib.sha256(Path(source).read_bytes()).hexdigest(),'nodes':len(nodes),'relations':len(relations),'tables':tables,'warnings':warnings,'status':'DOCX proof; ODT and GUI integration pending'}
    (dest/'import-report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2))
    nav='<nav>'+''.join('<a href="#'+n['id']+'">'+html.escape(n['title'])+'</a>' for n in nodes)+'</nav>'
    body=''.join('<section id="'+n['id']+'"><h2>'+html.escape(n['title'])+'</h2>'+n['content']+'</section>' for n in nodes)
    (dest/'preview.html').write_text('<!doctype html><html lang="nl"><meta charset="utf-8"><title>TLF Document Import proef</title><style>body{font:18px/1.6 system-ui;background:#172330;color:#edf5fc;margin:0 auto;padding:40px;max-width:1100px}nav a{display:block;color:#8fd7ff}section{margin-top:60px}table{border-collapse:collapse;width:100%;font-size:15px}td{border:1px solid #63758a;padding:8px}td p{margin:0}</style>'+nav+body+'</html>')
    print(json.dumps(report,ensure_ascii=False))
if __name__=='__main__': convert(sys.argv[1],sys.argv[2])
