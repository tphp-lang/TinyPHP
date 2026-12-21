TCC 独立编译器包（Linux/macOS 宿主）
====================================
位置无关：包根的 tcc / x86_64-win32-tcc / i386-win32-tcc 是启动脚本，
按脚本所在目录定位支持文件，可从任意工作目录调用（真实二进制在 bin/，
一般无需直接调用）。

  ./tcc hello.c -o hello                    本机程序
  ./x86_64-win32-tcc hello.c -o hello.exe   产出 64 位 Windows exe
  ./i386-win32-tcc hello.c -o hello.exe     产出 32 位 Windows exe
                                            （仅 x86_64 包含此目标）

包内自带 glibc 头文件/CRT/静态库（lib/tcc/include、lib/tcc/*.a）与
Linux UAPI 头，容器或精简系统里无需安装 libc6-dev 即可编译。
PE 交叉无需 sysroot：win32/ 内置头文件与导入库（kernel32.def 等）。

注意：启动器按"脚本所在目录"解析路径；如需通过符号链接调用，
请链接整个包目录，或直接调用 bin/ 内二进制并自行传 -B<包目录>。
