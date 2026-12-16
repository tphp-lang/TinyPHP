/* Db\Mysql 兼容层：Windows/旧版 mysql 头差异收敛（参照 vlib/db/mysql 的手法）。
 * 设计定案：缺库/缺头即显式编译错、不做静默降级——本头只收敛「有头但版本差异」。
 * 首版实际需求极窄：mysql.h 新旧版本对本库用到的 API（mysql_init/options/
 * real_connect/stmt 族/real_escape_string）签名一致，暂无强制兼容项；
 * 保留本头作为差异收敛点（如旧 MariaDB 的 my_socket/ STDCALL 差异出现时在此处理）。 */
#ifndef TPHP_DB_MYSQL_COMPAT_H
#define TPHP_DB_MYSQL_COMPAT_H

#endif
