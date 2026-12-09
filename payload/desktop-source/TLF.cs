using System;
using System.Diagnostics;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Web.WebView2.WinForms;
using Microsoft.Web.WebView2.Core;
class TWF : Form {
 string root=AppDomain.CurrentDomain.BaseDirectory, url; Process server; IntPtr job;
 WebView2 view = new WebView2(); bool closing=false;
 [DllImport("kernel32.dll",CharSet=CharSet.Unicode)] static extern IntPtr CreateJobObject(IntPtr a,string n);
 [DllImport("kernel32.dll")] static extern bool SetInformationJobObject(IntPtr j,int type,IntPtr info,uint size);
 [DllImport("kernel32.dll")] static extern bool AssignProcessToJobObject(IntPtr j,IntPtr p);
 [DllImport("kernel32.dll")] static extern bool TerminateJobObject(IntPtr j,uint code);
 [DllImport("kernel32.dll")] static extern bool CloseHandle(IntPtr h);
 [DllImport("dwmapi.dll")] static extern int DwmSetWindowAttribute(IntPtr hwnd,int attr,ref int value,int size);
 void ApplyCaption(bool dark){try{int mode=dark?1:0;DwmSetWindowAttribute(Handle,20,ref mode,4);int caption=dark?0x232220:0xDDDDD9;int text=dark?0xEEEEEE:0x292724;DwmSetWindowAttribute(Handle,35,ref caption,4);DwmSetWindowAttribute(Handle,36,ref text,4);}catch(Exception){}}
 [STAThread] static void Main(){Application.EnableVisualStyles();Application.SetCompatibleTextRenderingDefault(false);Application.Run(new TWF());}
 TWF(){Text="TransLucid Web Factory";Icon=System.Drawing.Icon.ExtractAssociatedIcon(Application.ExecutablePath);AutoScaleMode=AutoScaleMode.Dpi;AutoScaleDimensions=new System.Drawing.SizeF(96F,96F);FormBorderStyle=FormBorderStyle.Sizable;ControlBox=true;MinimizeBox=true;MaximizeBox=true;StartPosition=FormStartPosition.Manual;Size=new System.Drawing.Size(1100,750);MinimumSize=new System.Drawing.Size(640,480);WindowState=FormWindowState.Maximized;view.Dock=DockStyle.Fill;Controls.Add(view);var area=Screen.FromControl(this).WorkingArea;Location=new System.Drawing.Point(area.Left+Math.Max(0,(area.Width-Width)/2),area.Top+Math.Max(0,(area.Height-Height)/2));Shown+=async(s,e)=>await Start();FormClosed+=(s,e)=>Stop();}
 async Task Start(){try{
  if(File.Exists(Path.Combine(root,".twf-maintenance")) || File.Exists(Path.Combine(root,".tlf-maintenance"))) throw new Exception("Installation or recovery in progress. Finish recovery first.");
  string php=Path.Combine(root,"runtime","php","php.exe"), web=Path.Combine(root,"gui-web"), ext=Path.Combine(root,"runtime","php","ext").Replace('\\','/');
  if(!File.Exists(php)||!File.Exists(Path.Combine(web,"index.html")))throw new Exception("Place TWF.exe in the installation folder, alongside runtime and gui-web.");
  string template=Path.Combine(root,"runtime","php","tlf-php.ini-template");
  File.WriteAllText(Path.Combine(root,"runtime","php","php.ini"),File.ReadAllText(template).Replace("__TLF_EXTENSION_DIR__",ext),new UTF8Encoding(false));
  int port=0;for(int n=8890;n<=8910;n++){TcpListener l=new TcpListener(IPAddress.Loopback,n);try{l.Start();port=n;break;}catch(SocketException){}finally{l.Stop();}}
  if(port==0)throw new Exception("No available local port between 8890 and 8910.");url="http://127.0.0.1:"+port+"/";
  job=CreateJobObject(IntPtr.Zero,null);if(job==IntPtr.Zero)throw new Exception("Could not create the TLF process group.");
  IntPtr limits=Marshal.AllocHGlobal(144);try{for(int k=0;k<144;k++)Marshal.WriteByte(limits,k,0);Marshal.WriteInt32(limits,16,0x2000);if(!SetInformationJobObject(job,9,limits,144))throw new Exception("Could not configure TLF process cleanup.");}finally{Marshal.FreeHGlobal(limits);}
  ProcessStartInfo si=new ProcessStartInfo(php,"-d opcache.enable=0 -d opcache.enable_cli=0 -S 127.0.0.1:"+port+" -t "+Q(web)+" "+Q(Path.Combine(root,"bin","tlf-gui-router.php")));
  si.UseShellExecute=false;si.CreateNoWindow=true;si.WorkingDirectory=root;si.EnvironmentVariables["PHPRC"]=Path.Combine(root,"runtime","php");si.EnvironmentVariables["PHP_INI_SCAN_DIR"]="";si.EnvironmentVariables["TLF_WORKSPACE_ROOT"]=root;
  byte[] sessionKey=new byte[32];
  using(var rng=System.Security.Cryptography.RandomNumberGenerator.Create())rng.GetBytes(sessionKey);
  si.EnvironmentVariables["TWF_QA_SESSION_KEY"]=BitConverter.ToString(sessionKey).Replace("-","").ToLowerInvariant();
  Array.Clear(sessionKey,0,sessionKey.Length);
  server=Process.Start(si);if(!AssignProcessToJobObject(job,server.Handle))throw new Exception("Could not attach the local server to TLF process management.");
  bool ready=false;for(int i=0;i<60;i++){if(closing)return;if(server.HasExited)throw new Exception("The local PHP server stopped. Exit code "+server.ExitCode+".");try{HttpWebRequest r=(HttpWebRequest)WebRequest.Create(url+"__tlf_health__");r.Timeout=300;using(WebResponse resp=r.GetResponse())using(StreamReader reader=new StreamReader(resp.GetResponseStream()))ready=reader.ReadToEnd()=="TLF GUI";}catch(WebException){}if(ready)break;await Task.Delay(200);}
  if(!ready)throw new Exception("The local server did not become ready.");
  string profile=Path.Combine(root,"storage","rc1-webview2");
  CoreWebView2Environment env=await CoreWebView2Environment.CreateAsync(null,profile);if(closing)return;await view.EnsureCoreWebView2Async(env);
  view.CoreWebView2.NewWindowRequested+=(s,e)=>{e.Handled=true;Uri u;if(!Uri.TryCreate(e.Uri,UriKind.Absolute,out u))return;if(u.Scheme!="http"&&u.Scheme!="https")return;Process.Start(new ProcessStartInfo(u.AbsoluteUri){UseShellExecute=true});};
  view.CoreWebView2.WebMessageReceived+=(s,e)=>{try{Uri source;if(!Uri.TryCreate(e.Source,UriKind.Absolute,out source)||source.GetLeftPart(UriPartial.Authority)!=new Uri(url).GetLeftPart(UriPartial.Authority))return;string msg=e.TryGetWebMessageAsString();if(msg=="twf-appearance:dark"||msg=="twf-appearance:light"){ApplyCaption(msg.EndsWith(":dark"));view.CoreWebView2.PostWebMessageAsString("twf-native-caption");}}catch(Exception){}};
  view.Source=new Uri(url);
 }catch(Exception e){if(!closing){MessageBox.Show(e.Message+"\n\nMicrosoft WebView2 Runtime is required for the desktop window.","TWF could not start",MessageBoxButtons.OK,MessageBoxIcon.Error);Close();}}}
 static string Q(string s){return "\""+s+"\"";}
 void Stop(){closing=true;if(job!=IntPtr.Zero){TerminateJobObject(job,0);CloseHandle(job);job=IntPtr.Zero;}if(server!=null){try{if(!server.HasExited)server.Kill();}catch{}server.Dispose();}}
}
