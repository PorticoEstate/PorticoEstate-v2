import net.sf.jasperreports.engine.JasperCompileManager;

public class CompileReports {
	public static void main(String[] args) throws Exception {
		for (String source : args) {
			JasperCompileManager.compileReport(source);
			System.out.println(source + ": OK");
		}
	}
}
