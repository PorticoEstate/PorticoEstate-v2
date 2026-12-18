import net.sf.jasperreports.engine.JasperCompileManager;

public class CompileToFile {
	public static void main(String[] args) throws Exception {
		JasperCompileManager.compileReportToFile(args[0], args[1]);
	}
}
