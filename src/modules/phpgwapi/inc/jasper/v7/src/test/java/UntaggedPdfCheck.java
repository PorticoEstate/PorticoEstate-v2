import com.lowagie.text.pdf.PdfName;
import com.lowagie.text.pdf.PdfReader;
import com.lowagie.text.pdf.parser.PdfTextExtractor;

public class UntaggedPdfCheck {
	public static void main(String[] args) throws Exception {
		PdfReader pdf = new PdfReader(System.in);
		try {
			if (pdf.getCatalog().getAsDict(PdfName.STRUCTTREEROOT) != null) {
				throw new IllegalStateException("PDF is unexpectedly tagged");
			}
			if (pdf.getNumberOfPages() != 1
				|| !new PdfTextExtractor(pdf).getTextFromPage(1).contains("Jasper bridge smoke test")) {
				throw new IllegalStateException("PDF content is missing");
			}
		} finally {
			pdf.close();
		}
	}
}
