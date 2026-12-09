using System;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Collections.Generic;

internal static class Program {
    private static readonly string BaseDirectory = AppDomain.CurrentDomain.BaseDirectory;

    private static int Main(string[] args) {
        Console.OutputEncoding = System.Text.Encoding.UTF8;
        Console.WriteLine("SSP1126_INSPECT_BUILD=2026-12-09-r3");
        Console.WriteLine("BRIDGE_BASE_DIRECTORY: " + BaseDirectory);
        AppDomain.CurrentDomain.AssemblyResolve += ResolveDependency;
        if (args.Length == 2 && String.Equals(args[0], "connection-test", StringComparison.OrdinalIgnoreCase))
            return RunConnectionTest(args[1]);
        if (args.Length != 1 || !String.Equals(args[0], "inspect", StringComparison.OrdinalIgnoreCase)) {
            Console.WriteLine("Usage: Ssp1126Bridge.exe inspect | connection-test <private-ip>");
            Console.WriteLine("connection-test فقط Echo/ConnectionTest SDK را اجرا می‌کند و خرید یا پرداخت نیست.");
            return 2;
        }
        var sdkPath = Path.Combine(BaseDirectory, "SSP1126.PcPos.dll");
        if (!File.Exists(sdkPath)) {
            Console.Error.WriteLine("SSP1126.PcPos.dll در پوشه drivers پیدا نشد: " + sdkPath);
            return 3;
        }

        try {
            var sdk = Assembly.LoadFrom(sdkPath);
            PrintAssembly(sdk, "SSP1126 SDK");
            foreach (var reference in sdk.GetReferencedAssemblies().OrderBy(a => a.Name))
                Console.WriteLine("REFERENCE: " + reference.FullName);

            Type[] types;
            try { types = sdk.GetExportedTypes(); }
            catch (ReflectionTypeLoadException ex) {
                types = ex.Types.Where(t => t != null && (t.IsPublic || t.IsNestedPublic)).ToArray();
                foreach (var error in ex.LoaderExceptions.Where(e => e != null))
                    Console.WriteLine("LOAD_WARNING: " + Safe(error.GetType().FullName + ": " + error.Message));
            }

            Console.WriteLine();
            Console.WriteLine("EXPORTED_TYPE_COUNT: " + types.Length);
            foreach (var type in types.OrderBy(t => t.FullName)) PrintType(type);

            var loggerPath = Path.Combine(BaseDirectory, "Sep.Logger.dll");
            if (File.Exists(loggerPath)) {
                Console.WriteLine();
                PrintAssembly(Assembly.LoadFrom(loggerPath), "SEP Logger dependency");
            } else {
                Console.WriteLine();
                Console.WriteLine("OPTIONAL_DEPENDENCY_MISSING: Sep.Logger.dll (اگر SDK به آن نیاز داشته باشد، کنار Bridge قرار دهید)");
            }

            Console.WriteLine();
            Console.WriteLine("INSPECTION_ONLY: no COM activation, no terminal connection, no protocol frame and no payment command was sent.");
            Console.WriteLine("NEXT_STEP: share the complete output with the integration developer; vendor DLLs themselves are not copied into this report.");
            return 0;
        } catch (Exception ex) {
            Console.Error.WriteLine("SDK_INSPECTION_FAILED: " + Safe(ex.ToString()));
            return 4;
        }
    }

    private static int RunConnectionTest(string host) {
        if (!System.Net.IPAddress.TryParse(host, out var address) ||
            address.AddressFamily != System.Net.Sockets.AddressFamily.InterNetwork) {
            Console.Error.WriteLine("INVALID_IP: یک IPv4 معتبر وارد کنید.");
            return 2;
        }
        var b = address.GetAddressBytes();
        var isPrivate = b[0] == 10 || (b[0] == 172 && b[1] >= 16 && b[1] <= 31) ||
                        (b[0] == 192 && b[1] == 168) || (b[0] == 169 && b[1] == 254);
        if (!isPrivate) {
            Console.Error.WriteLine("PRIVATE_IP_REQUIRED: فقط IP خصوصی مجاز است.");
            return 2;
        }

        object factory = null;
        try {
            var sdkPath = Path.Combine(BaseDirectory, "SSP1126.PcPos.dll");
            if (!File.Exists(sdkPath)) throw new FileNotFoundException("SSP1126.PcPos.dll پیدا نشد.", sdkPath);
            var sdk = Assembly.LoadFrom(sdkPath);
            var factoryType = sdk.GetType("SSP1126.PcPos.BaseClasses.PcPosFactory", true);
            factory = Activator.CreateInstance(factoryType);
            if (factory == null) throw new InvalidOperationException("ساخت PcPosFactory ناموفق بود.");

            var init = factoryType.GetMethod("Initialization", new[] {
                sdk.GetType("SSP1126.PcPos.Infrastructure.ResponseLanguage"),
                typeof(int),
                sdk.GetType("SSP1126.PcPos.Infrastructure.AsyncType")
            });
            var setLan = factoryType.GetMethod("SetLan", new[] { typeof(string) });
            var connectionTest = factoryType.GetMethod("ConnectionTest", Type.EmptyTypes);
            if (init == null || setLan == null || connectionTest == null)
                throw new MissingMethodException("امضای لازم Initialization/SetLan/ConnectionTest در DLL پیدا نشد.");

            var languageType = sdk.GetType("SSP1126.PcPos.Infrastructure.ResponseLanguage", true);
            var asyncType = sdk.GetType("SSP1126.PcPos.Infrastructure.AsyncType", true);
            init.Invoke(factory, new[] { Enum.Parse(languageType, "Persian"), (object)10000, Enum.Parse(asyncType, "Sync") });
            var accepted = Convert.ToBoolean(setLan.Invoke(factory, new object[] { address.ToString() }));
            Console.WriteLine("SET_LAN_ACCEPTED: " + accepted);
            if (!accepted) {
                Console.WriteLine("CONNECTION_TEST: not-run");
                return 5;
            }

            Console.WriteLine("SDK_CONNECTION_TEST: started");
            var result = connectionTest.Invoke(factory, null);
            if (result == null) {
                Console.WriteLine("SDK_RESULT: null");
                return 6;
            }
            var resultType = result.GetType();
            var code = resultType.GetProperty("ResponseCode");
            var description = resultType.GetProperty("ResponseDescription");
            var terminalId = resultType.GetProperty("TerminalId");
            Console.WriteLine("RESPONSE_CODE: " + Safe(Convert.ToString(code == null ? null : code.GetValue(result, null))));
            Console.WriteLine("RESPONSE_DESCRIPTION: " + Safe(Convert.ToString(description == null ? null : description.GetValue(result, null))));
            Console.WriteLine("TERMINAL_ID_PRESENT: " + !String.IsNullOrWhiteSpace(Convert.ToString(terminalId == null ? null : terminalId.GetValue(result, null))));
            Console.WriteLine("PAYMENT_COMMAND_SENT: no");
            return 0;
        } catch (TargetInvocationException ex) {
            var cause = ex.InnerException ?? ex;
            Console.Error.WriteLine("SDK_CONNECTION_TEST_FAILED: " + Safe(cause.GetType().FullName + ": " + cause.Message));
            return 7;
        } catch (Exception ex) {
            Console.Error.WriteLine("SDK_CONNECTION_TEST_FAILED: " + Safe(ex.GetType().FullName + ": " + ex.Message));
            return 8;
        } finally {
            if (factory != null) {
                try {
                    var dispose = factory.GetType().GetMethod("Dispose", Type.EmptyTypes);
                    if (dispose != null) dispose.Invoke(factory, null);
                } catch { }
            }
        }
    }

    private static void PrintAssembly(Assembly assembly, string label) {
        Console.WriteLine();
        Console.WriteLine("=== " + label + " ===");
        Console.WriteLine("ASSEMBLY: " + assembly.FullName);
        Console.WriteLine("LOCATION: " + Safe(assembly.Location));
        var guid = assembly.GetCustomAttributes(typeof(GuidAttribute), false).Cast<GuidAttribute>().FirstOrDefault();
        if (guid != null) Console.WriteLine("ASSEMBLY_GUID: " + guid.Value);
        Console.WriteLine("IMAGE_RUNTIME: " + assembly.ImageRuntimeVersion);
        Console.WriteLine("GLOBAL_CACHE: " + assembly.GlobalAssemblyCache);
    }

    private static void PrintType(Type type) {
        Console.WriteLine();
        Console.WriteLine("TYPE: " + type.FullName);
        Console.WriteLine("KIND: " + (type.IsInterface ? "interface" : type.IsEnum ? "enum" : type.IsValueType ? "struct" : type.IsAbstract ? "abstract-class" : "class"));
        Console.WriteLine("VISIBILITY: " + (type.IsPublic || type.IsNestedPublic ? "public" : "non-public"));
        Console.WriteLine("BASE: " + (type.BaseType == null ? "(none)" : TypeName(type.BaseType)));
        Console.WriteLine("INTERFACES: " + String.Join(", ", type.GetInterfaces().Select(TypeName).OrderBy(x => x)));
        PrintAttribute<GuidAttribute>(type, "GUID");
        PrintAttribute<ProgIdAttribute>(type, "PROGID");
        PrintAttribute<ClassInterfaceAttribute>(type, "CLASS_INTERFACE");

        if (type.IsEnum) {
            foreach (var name in Enum.GetNames(type)) {
                var value = Convert.ChangeType(Enum.Parse(type, name), Enum.GetUnderlyingType(type));
                Console.WriteLine("ENUM_VALUE: " + name + " = " + value);
            }
        }

        const BindingFlags flags = BindingFlags.Public | BindingFlags.Instance | BindingFlags.Static | BindingFlags.DeclaredOnly;
        foreach (var ctor in type.GetConstructors(flags).OrderBy(c => c.GetParameters().Length))
            Console.WriteLine("CTOR: " + type.Name + "(" + Parameters(ctor.GetParameters()) + ")");
        foreach (var method in type.GetMethods(flags).OrderBy(m => m.Name).ThenBy(m => m.GetParameters().Length))
            Console.WriteLine("METHOD: " + (method.IsStatic ? "static " : "instance ") + TypeName(method.ReturnType) + " " + method.Name + "(" + Parameters(method.GetParameters()) + ")");
        foreach (var property in type.GetProperties(flags).OrderBy(p => p.Name)) {
            var accessors = property.GetAccessors(true);
            Console.WriteLine("PROPERTY: " + TypeName(property.PropertyType) + " " + property.Name +
                " [" + (accessors.Any(a => a.IsStatic) ? "static" : "instance") +
                (property.CanRead ? ",get" : "") + (property.CanWrite ? ",set" : "") + "]");
            foreach (var index in property.GetIndexParameters())
                Console.WriteLine("PROPERTY_INDEX: " + property.Name + "(" + Parameters(new[] { index }) + ")");
        }
        foreach (var ev in type.GetEvents(flags).OrderBy(e => e.Name))
            Console.WriteLine("EVENT: " + TypeName(ev.EventHandlerType) + " " + ev.Name);
        foreach (var field in type.GetFields(flags).OrderBy(f => f.Name))
            Console.WriteLine("FIELD: " + (field.IsStatic ? "static " : "instance ") + TypeName(field.FieldType) + " " + field.Name);
    }

    private static void PrintAttribute<T>(MemberInfo member, string label) where T : Attribute {
        try {
            var attr = member.GetCustomAttributes(typeof(T), false).Cast<T>().FirstOrDefault();
            if (attr is GuidAttribute guid) Console.WriteLine(label + ": " + guid.Value);
            else if (attr is ProgIdAttribute progid) Console.WriteLine(label + ": " + progid.Value);
            else if (attr is ClassInterfaceAttribute classInterface) Console.WriteLine(label + ": " + classInterface.Value);
        } catch { }
    }

    private static string Parameters(ParameterInfo[] parameters) {
        return String.Join(", ", parameters.Select(p =>
            (p.IsOut ? "out " : p.ParameterType.IsByRef ? "ref " : "") +
            TypeName(p.ParameterType.IsByRef ? p.ParameterType.GetElementType() : p.ParameterType) +
            " " + p.Name +
            (p.IsOptional ? " [optional" + (p.DefaultValue == DBNull.Value ? "" : ", default=" + Safe(Convert.ToString(p.DefaultValue))) + "]" : "")));
    }

    private static string TypeName(Type type) {
        if (type == null) return "(unknown)";
        if (type.IsByRef) return TypeName(type.GetElementType()) + "&";
        if (type.IsPointer) return TypeName(type.GetElementType()) + "*";
        if (type.IsArray) return TypeName(type.GetElementType()) + "[" + new string(',', type.GetArrayRank() - 1) + "]";
        if (type.IsGenericType)
            return (type.GetGenericTypeDefinition().FullName ?? type.Name).Split('`')[0] +
                "<" + String.Join(", ", type.GetGenericArguments().Select(TypeName)) + ">";
        return type.FullName ?? type.Name;
    }

    private static Assembly ResolveDependency(object sender, ResolveEventArgs args) {
        var name = new AssemblyName(args.Name).Name + ".dll";
        var path = Path.Combine(BaseDirectory, name);
        return File.Exists(path) ? Assembly.LoadFrom(path) : null;
    }

    private static string Safe(string value) {
        return String.Join(" ", (value ?? "").Split(new[] { '\r', '\n', '\t' }, StringSplitOptions.RemoveEmptyEntries)).Trim();
    }
}