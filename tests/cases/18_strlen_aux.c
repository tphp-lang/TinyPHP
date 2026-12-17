/* strFromC 显式长度测试缓冲：含嵌入 NUL（65, 0, 66, 67） */
static const char bin_buf[] = {65, 0, 66, 67};

void *bin_data(void)
{
    return (void *)bin_buf;
}

int bin_len(void)
{
    return 4;
}
