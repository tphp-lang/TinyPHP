# 编译器

```sh
  _____ _             ____  _   _ ____
 |_   _(_)_ __  _   _|  _ \| | | | |_) |
  | | | | '_ \| |_| | |_| | |/ / _ \|  __/
  |_| |_|_| |_|\__, |_| |_| /_/ \_\_| |_|
                |___/

用法: php main.php [命令] [file.tp ... | 目录] [选项]

命令:
  build         编译为可执行文件（默认）
  run           编译后立即运行生成的可执行文件（仅本机目标）

选项:
  -o <path>     输出路径（默认当前目录 <入口文件名>[.exe]；C 源码默认输出到 build/，
                -o 时与产物同目录）
  --emit-c      只生成 C 源码，不调用 C 编译器
  --mem-stats   退出时打印内存分配/释放统计（leaks=N）
  --cc <name>   C 编译器：tcc（默认）/ gcc / clang
  -os <name>    目标系统：windows / linux / darwin（macOS 宿主默认 darwin）
  -arch <name>  目标架构：x86_64（默认）/ i386(windows) / arm64(linux)
  --no-main     不生成 main()（库模式，供固件/宿主程序调用）
  --cflag <arg> 透传参数给 C 编译器（可多次使用）

帮助:
  -h, --help    显示帮助
  -v, --version 显示版本
```

> - 文件必须是 `*.tp` 文件；可传多个文件或一个目录（目录 = 递归收集全部 `.tp`，
>   跳过 `vendor/`、`build/`、`.git/` 与任何以 `.` 开头的隐藏目录）
> - 命令可省略（默认 `build`）
> - 入口 = 含 `function main` 的文件（产物命名取入口文件，与参数顺序无关）

## 命令

```sh
php main.php build index.tp             # 单文件（build 为默认，可省略）
php main.php run index.tp               # 编译并立即运行

php main.php build index.tp config.tp ...   # 多文件（其余 *.tp 免 import 直接可见）
php main.php run .                      # 当前目录递归的全部 *.tp 文件
```

## 选项

```sh
php main.php build index.tp -o out.exe      # 输出路径（C 源码与产物同目录）
php main.php build . --emit-c               # 只生成 C 源码（build/ 目录）
php main.php build index.tp --mem-stats     # 退出打印内存统计（leaks=N）
php main.php build main.tp -os linux -arch arm64   # → Linux arm64 静态 ELF（musl）
php main.php build main.tp --no-main        # 库模式：不生成 main()，只输出 C 源码
```

## 多文件与命名空间

- 多文件合并编译为同一程序，符号免 import；入口 = 含 `function main` 的文件
- 每文件最多一个 `namespace` 声明，须为文件第一条声明
- **多文件编译时 namespace 必须与相对公共根目录的路径一致**
  （全部输入的公共根目录为基准，如 `math/geometry.tp` → `namespace math;`）；
  单文件编译不校验路径映射
- 入口文件用 `use` 导入其他命名空间的类/函数/常量（支持 `as` 别名、
  `function` / `const` 前缀与 `use A\{B, C as D, function f, const K}` 分组语法），
  也可直接写全限定名
