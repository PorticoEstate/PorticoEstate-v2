import java.sql.Connection;
import java.sql.SQLException;
import java.util.HashMap;

import net.sf.jasperreports.engine.JREmptyDataSource;
import net.sf.jasperreports.engine.JRException;
import net.sf.jasperreports.engine.JRRuntimeException;
import net.sf.jasperreports.engine.JasperCompileManager;
import net.sf.jasperreports.engine.JasperFillManager;
import net.sf.jasperreports.engine.JasperPrint;
import net.sf.jasperreports.engine.JasperReport;
import net.sf.jasperreports.engine.util.JRLoader;
import net.sf.jasperreports.engine.export.HtmlExporter;
import net.sf.jasperreports.engine.export.JRCsvExporter;
import net.sf.jasperreports.engine.export.ooxml.JRDocxExporter;
import net.sf.jasperreports.engine.export.ooxml.JRXlsxExporter;
import net.sf.jasperreports.export.SimpleExporterInput;
import net.sf.jasperreports.export.SimpleHtmlExporterOutput;
import net.sf.jasperreports.export.SimpleOutputStreamExporterOutput;
import net.sf.jasperreports.export.SimpleWriterExporterOutput;
import net.sf.jasperreports.export.SimpleXlsReportConfiguration;
import net.sf.jasperreports.export.SimpleXlsxReportConfiguration;
import net.sf.jasperreports.pdf.JRPdfExporter;
import net.sf.jasperreports.pdf.SimplePdfExporterConfiguration;
import net.sf.jasperreports.poi.export.JRXlsExporter;

class CustomJasperReport {
	private final String name;
	private final String source;
	private JasperPrint jasperPrint;

	public CustomJasperReport(String name, String source) {
		this.name = name;
		this.source = source;
	}

	public void generateReport(HashMap<String, Object> parameters, JasperConnection jc) {
		JasperReport report;
		try {
			report = source.toLowerCase(java.util.Locale.ROOT).endsWith(".jasper")
				? (JasperReport) JRLoader.loadObjectFromFile(source)
				: JasperCompileManager.compileReport(source);
		} catch (JRException | JRRuntimeException | ClassCastException e) {
			System.err.println("Unable to load report template.");
			System.exit(201);
			return;
		}

		try (Connection connection = jc.makeConnection()) {
			jasperPrint = connection == null
				? JasperFillManager.fillReport(report, null, new JREmptyDataSource(50))
				: JasperFillManager.fillReport(report, parameters, connection);
		} catch (JRException | SQLException e) {
			System.err.println("Unable to fill report.");
			System.exit(202);
		}
	}

	public void generatePdf() {
		requirePrint();
		JRPdfExporter exporter = new JRPdfExporter();
		exporter.setExporterInput(new SimpleExporterInput(jasperPrint));
		exporter.setExporterOutput(new SimpleOutputStreamExporterOutput(System.out));
		SimplePdfExporterConfiguration configuration = new SimplePdfExporterConfiguration();
		configuration.setTagged(false);
		configuration.setOverrideHints(true);
		exporter.setConfiguration(configuration);
		try {
			exporter.exportReport();
		} catch (JRException | JRRuntimeException e) {
			System.err.println("Unable to export report to PDF.");
			System.exit(204);
		}
	}

	public void generateCSV() {
		requirePrint();
		JRCsvExporter exporter = new JRCsvExporter();
		exporter.setExporterInput(new SimpleExporterInput(jasperPrint));
		exporter.setExporterOutput(new SimpleWriterExporterOutput(System.out));
		try {
			exporter.exportReport();
		} catch (JRException e) {
			System.err.println("Unable to export report to CSV.");
			System.exit(205);
		}
	}

	public void generateJRXls() {
		requirePrint();
		JRXlsExporter exporter = new JRXlsExporter();
		exporter.setExporterInput(new SimpleExporterInput(jasperPrint));
		exporter.setExporterOutput(new SimpleOutputStreamExporterOutput(System.out));
		SimpleXlsReportConfiguration configuration = new SimpleXlsReportConfiguration();
		configuration.setOnePagePerSheet(true);
		configuration.setDetectCellType(true);
		configuration.setCollapseRowSpan(false);
		exporter.setConfiguration(configuration);
		try {
			exporter.exportReport();
		} catch (JRException e) {
			System.err.println("Unable to export report to XLS.");
			System.exit(206);
		}
	}

	public void generateJExcel() {
		requirePrint();
		JRXlsxExporter exporter = new JRXlsxExporter();
		exporter.setExporterInput(new SimpleExporterInput(jasperPrint));
		exporter.setExporterOutput(new SimpleOutputStreamExporterOutput(System.out));
		SimpleXlsxReportConfiguration configuration = new SimpleXlsxReportConfiguration();
		configuration.setOnePagePerSheet(true);
		configuration.setDetectCellType(true);
		configuration.setCollapseRowSpan(false);
		exporter.setConfiguration(configuration);
		try {
			exporter.exportReport();
		} catch (JRException e) {
			System.err.println("Unable to export report to XLSX.");
			System.exit(206);
		}
	}

	public void generateXhtml() {
		requirePrint();
		HtmlExporter exporter = new HtmlExporter();
		exporter.setExporterInput(new SimpleExporterInput(jasperPrint));
		exporter.setExporterOutput(new SimpleHtmlExporterOutput(System.out));
		try {
			exporter.exportReport();
		} catch (JRException e) {
			System.err.println("Unable to export report to XHTML.");
			System.exit(218);
		}
	}

	public void generateDocx() {
		requirePrint();
		JRDocxExporter exporter = new JRDocxExporter();
		exporter.setExporterInput(new SimpleExporterInput(jasperPrint));
		exporter.setExporterOutput(new SimpleOutputStreamExporterOutput(System.out));
		try {
			exporter.exportReport();
		} catch (JRException e) {
			System.err.println("Unable to export report to DOCX.");
			System.exit(219);
		}
	}

	private void requirePrint() {
		if (jasperPrint == null) {
			System.err.println("Report has not been filled.");
			System.exit(203);
		}
	}

	public String getName() {
		return name;
	}
}
