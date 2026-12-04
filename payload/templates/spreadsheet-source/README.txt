TransLucid Web Factory – Spreadsheet Source
Use example.csv as a starting point. Excel (.xlsx) and LibreOffice Calc (.ods)
workbooks use a worksheet called Pages and an optional Relations worksheet.
CSV uses one table. Use parent and jumps columns to express relationships.
Required column: title. Give each page a unique id and use that id in parent and jumps.
Use home=yes on exactly one published page. Use status=draft for unpublished pages.
Use navigation=yes or no, and numeric sort values for order.
Optional Relations worksheet columns: from,to,type,label (type: child or jump).
The image column may contain a relative image path. Supply the matching media folder.
Missing local images produce warnings and are omitted; reimport with the media folder to restore them.
