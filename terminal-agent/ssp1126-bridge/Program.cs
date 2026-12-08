using System;
using System.IO;
using System.Linq;
using System.Reflection;

internal static class Program {
    private static string driversDirectory = AppDomain.CurrentDomain.BaseDirectory;

    private static int Main(string[] args) {
        Console.WriteLine("SSP1126_INSPECT_BUILD=2026-12-08-r2");
        Console.WriteLine("BRIDGE_BASE_DIRECTORY: " + driversDirectory);
        if (args.Length != 1 || !String.Equals(args[0], "inspect", StringComparison.OrdinalIgnoreCase)) {
            Console.WriteLine("این ابزار فعلاً فقط برای بررسی غیرمالی SDK است.");
            Console.WriteLine("Usage: Ssp1126Bridge.exe inspect");
            Console.WriteLine("هیچ فرمان خرید یا تراکنش بانکی اجرا نمی‌شود.");
            return 2;
        }

        var sdkPath = Path.Combine(driversDirectory, "SSP1126.PcPos.dll");
        if (!File.Exists(sdkPath)) {
            Console.Error.WriteLine("SSP1126.PcPos.dll در همین پوشه پیدا نشد.");
            return 3;
        }

        AppDomain.CurrentDomain.AssemblyResolve += ResolveDependency;
        try {
            var sdk = Assembly.LoadFrom(sdkPath);
            Console.WriteLine("ASSEMBLY: " + sdk.FullName);
            Type[] types;
            try { types = sdk.GetExportedTypes(); }
            catch (ReflectionTypeLoadException ex) {
                types = ex.Types.Where(t => t != null && t.IsPublic).ToArray();
                foreach (var loaderError in ex.LoaderExceptions.Where(e => e != null))
                    Console.WriteLine("LOAD_WARNING: " + Safe(loaderError.Message));
            }

            foreach (var type in types.Where(t =>
                t.FullName.IndexOf("PcPosFactory", StringComparison.OrdinalIgnoreCase) >= 0 ||
                t.FullName.IndexOf("PosResult", StringComparison.OrdinalIgnoreCase) >= 0 ||
                t.FullName.EndsWith(".IPcPos", StringComparison.OrdinalIgnoreCase))) {
                Console.WriteLine();
                Console.WriteLine("TYPE: " + type.FullName + " [" + (type.IsInterface ? "interface" : "class") + "]");
                foreach (var method in type.GetMethods(BindingFlags.Public | BindingFlags.Instance | BindingFlags.Static | BindingFlags.DeclaredOnly)
                    .OrderBy(m => m.Name)) {
                    var parameters = String.Join(", ", method.GetParameters().Select(p =>
                        (p.ParameterType.IsByRef ? p.ParameterType.GetElementType().FullName + "&" : p.ParameterType.FullName)
                        + " " + p.Name + (p.IsOptional ? " [optional]" : "")));
                    Console.WriteLine("METHOD: " + method.ReturnType.FullName + " " + method.Name + "(" + parameters + ")");
                }
                foreach (var property in type.GetProperties(BindingFlags.Public | BindingFlags.Instance | BindingFlags.Static | BindingFlags.DeclaredOnly)
                    .OrderBy(p => p.Name))
                    Console.WriteLine("PROPERTY: " + property.PropertyType.FullName + " " + property.Name);
            }
            Console.WriteLine();
            Console.WriteLine("INSPECTION_ONLY: no terminal connection and no payment command was sent.");
            return 0;
        } catch (Exception ex) {
            Console.Error.WriteLine("SDK_INSPECTION_FAILED: " + Safe(ex.ToString()));
            return 4;
        }
    }

    private static Assembly ResolveDependency(object sender, ResolveEventArgs args) {
        var name = new AssemblyName(args.Name).Name + ".dll";
        var path = Path.Combine(driversDirectory, name);
        return File.Exists(path) ? Assembly.LoadFrom(path) : null;
    }

    private static string Safe(string value) {
        return String.Join(" ", (value ?? "").Split(new[] { '\r', '\n', '\t' }, StringSplitOptions.RemoveEmptyEntries)).Trim();
    }
}
