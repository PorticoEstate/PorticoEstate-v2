import java.lang.reflect.Proxy;
import java.sql.Connection;
import java.sql.PreparedStatement;
import java.sql.Types;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.HashMap;
import java.util.List;
import javax.sql.rowset.CachedRowSet;
import javax.sql.rowset.RowSetMetaDataImpl;
import javax.sql.rowset.RowSetProvider;
import com.lowagie.text.pdf.PdfName;
import com.lowagie.text.pdf.PdfReader;
import net.sf.jasperreports.engine.JRPrintElement;
import net.sf.jasperreports.engine.JRPrintFrame;
import net.sf.jasperreports.engine.JRPrintPage;
import net.sf.jasperreports.engine.JRPrintText;
import net.sf.jasperreports.engine.JasperCompileManager;
import net.sf.jasperreports.engine.JasperFillManager;
import net.sf.jasperreports.engine.JasperPrint;
import net.sf.jasperreports.export.SimpleExporterInput;
import net.sf.jasperreports.export.SimpleOutputStreamExporterOutput;
import net.sf.jasperreports.pdf.JRPdfExporter;
import net.sf.jasperreports.pdf.SimplePdfExporterConfiguration;
import java.io.ByteArrayOutputStream;

public class ActivityFixture {
	public static void main(String[] args) throws Exception {
		HashMap<String, Object> parameters = new HashMap<>();
		parameters.put("BK_DATE_FROM", "2025-06-01");
		parameters.put("BK_DATE_TO", "2025-06-30");
		parameters.put("BK_FROM_HOUR", "0");
		parameters.put("BK_TO_HOUR", "24");
		parameters.put("BK_RESOURCES", "42");
		parameters.put("BK_WEEKDAYS", "0,1,2,3,4,5,6");
		Connection connection = (Connection) Proxy.newProxyInstance(ActivityFixture.class.getClassLoader(),
			new Class<?>[]{Connection.class}, (proxy, method, values) -> {
				if (method.getName().equals("prepareStatement")) {
					String sql = (String) values[0];
					return Proxy.newProxyInstance(ActivityFixture.class.getClassLoader(),
						new Class<?>[]{PreparedStatement.class}, (statement, operation, arguments) -> {
							if (operation.getName().equals("executeQuery")) {
								return rows(sql);
							}
							return defaultValue(operation.getReturnType());
						});
				}
				return defaultValue(method.getReturnType());
			});
		JasperPrint print = JasperFillManager.fillReport(JasperCompileManager.compileReport(args[0]), parameters, connection);
		if (print.getPages().size() != 1) {
			throw new AssertionError("Expected one report page");
		}
		List<String> actual = new ArrayList<>();
		for (JRPrintPage page : print.getPages()) {
			collectText(page.getElements(), actual);
		}
		List<String> expected = Arrays.asList(
			"Deltagere per aldersgruppe pr aktivitet", "(2025-06-01 - 2025-06-30)",
			"(0:00 - 24:00)", "Bygg/Anlegg: Fixture building",
			"Adults", "M", "K", "Children", "M", "K", "TOTAL", "M", "K",
			"Football", "0", "0", "13", "17", "13", "17",
			"Swimming", "3", "5", "7", "11", "10", "16",
			"TOTAL", "3", "5", "20", "28", "23", "33");
		if (!expected.equals(actual)) {
			throw new AssertionError("Unexpected activity crosstab: " + actual);
		}
		ByteArrayOutputStream output = new ByteArrayOutputStream();
		JRPdfExporter exporter = new JRPdfExporter();
		exporter.setExporterInput(new SimpleExporterInput(print));
		exporter.setExporterOutput(new SimpleOutputStreamExporterOutput(output));
		SimplePdfExporterConfiguration configuration = new SimplePdfExporterConfiguration();
		configuration.setTagged(false);
		configuration.setOverrideHints(true);
		exporter.setConfiguration(configuration);
		exporter.exportReport();
		PdfReader pdf = new PdfReader(output.toByteArray());
		try {
			if (pdf.getCatalog().getAsDict(PdfName.STRUCTTREEROOT) != null) {
				throw new AssertionError("PDF is unexpectedly tagged");
			}
		} finally {
			pdf.close();
		}
		System.out.println("Activity report fixture: OK");
	}

	private static CachedRowSet rows(String sql) throws Exception {
		CachedRowSet rows = RowSetProvider.newFactory().createCachedRowSet();
		RowSetMetaDataImpl metadata = new RowSetMetaDataImpl();
		boolean main = sql.toLowerCase(java.util.Locale.ROOT).contains("as building_id");
		String[] names = main ? new String[]{"building_id", "building_name"}
			: new String[]{"activity_name", "aname", "male", "female"};
		metadata.setColumnCount(names.length);
		for (int i = 0; i < names.length; i++) {
			metadata.setColumnName(i + 1, names[i]);
			metadata.setColumnLabel(i + 1, names[i]);
			metadata.setColumnType(i + 1, main ? (i == 0 ? Types.INTEGER : Types.VARCHAR)
				: (i < 2 ? Types.VARCHAR : Types.INTEGER));
		}
		rows.setMetaData(metadata);
		if (main) {
			addRow(rows, 1, "Fixture building");
		} else {
			addRow(rows, "Swimming", "Adults", 3, 5);
			addRow(rows, "Swimming", "Children", 7, 11);
			addRow(rows, "Football", "Children", 13, 17);
		}
		rows.beforeFirst();
		return rows;
	}

	private static void addRow(CachedRowSet rows, Object... values) throws Exception {
		rows.moveToInsertRow();
		for (int i = 0; i < values.length; i++) {
			rows.updateObject(i + 1, values[i]);
		}
		rows.insertRow();
		rows.moveToCurrentRow();
	}

	private static void collectText(List<JRPrintElement> elements, List<String> result) {
		for (JRPrintElement element : elements) {
			if (element instanceof JRPrintText) {
				String text = ((JRPrintText) element).getFullText();
				if (text != null && !text.isBlank()) {
					result.add(text.replace("\n", " "));
				}
			} else if (element instanceof JRPrintFrame) {
				collectText(((JRPrintFrame) element).getElements(), result);
			}
		}
	}

	private static Object defaultValue(Class<?> type) {
		if (type == boolean.class) return false;
		if (type == int.class) return 0;
		if (type == long.class) return 0L;
		return null;
	}
}
