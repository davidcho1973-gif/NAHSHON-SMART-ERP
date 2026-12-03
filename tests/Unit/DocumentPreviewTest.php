<?php
namespace Tests\Unit;

use App\Models\IntelligentDocument;
use App\Support\DocumentPreview;
use Tests\TestCase;

class DocumentPreviewTest extends TestCase
{
    public function test_inline_formats_follow_the_authorized_preview_capabilities(): void
    {
        foreach (['pdf'=>'pdf','xlsx'=>'office','xls'=>'office','csv'=>'office','docx'=>'office','png'=>'image','jpg'=>'image','eml'=>'email','txt'=>'text','dwg'=>null,'dxf'=>null,'tiff'=>null] as $extension=>$kind) {
            $document = new IntelligentDocument(['extension'=>$extension,'original_file_name'=>'example.'.$extension]);
            $this->assertSame($kind, DocumentPreview::kind($document), $extension);
        }
        $this->assertSame('pdf', DocumentPreview::kind(new IntelligentDocument(['mime_type'=>'application/pdf'])));
        $this->assertSame('office', DocumentPreview::kind(new IntelligentDocument(['original_file_name'=>'BOOK.XLSX'])));
    }
}
