<?php
declare (strict_types = 1);

namespace app\command;

use app\service\Stat;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Option;

/**
 * 统计日聚合
 *   php think stat:aggregate             # 补算最近 2 天（含今天）
 *   php think stat:aggregate --days=7    # 补算最近 7 天
 *   php think stat:aggregate --date=2026-12-15
 */
class StatAggregate extends Command
{
    protected function configure()
    {
        $this->setName('stat:aggregate')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '补算最近几天（含今天）', 2)
            ->addOption('date', null, Option::VALUE_OPTIONAL, '只聚合某一天（YYYY-MM-DD）', '')
            ->addOption('prune', null, Option::VALUE_OPTIONAL, '同时清理多少天前的明细（0 表示不清理）', 0)
            ->setDescription('聚合站内统计数据到日聚合表');
    }

    protected function execute(Input $input, Output $output)
    {
        $date = trim((string) $input->getOption('date'));
        if ($date !== '') {
            $r = Stat::aggregate($date);
            $output->writeln(json_encode($r, JSON_UNESCAPED_UNICODE));
        } else {
            $days = max(1, min(90, (int) $input->getOption('days')));
            foreach (Stat::aggregateRecent($days) as $r) {
                $output->writeln(json_encode($r, JSON_UNESCAPED_UNICODE));
            }
        }

        $prune = (int) $input->getOption('prune');
        if ($prune > 0) {
            $output->writeln('pruned=' . Stat::prune($prune));
        }

        $output->writeln('<info>统计聚合完成</info>');
        return 0;
    }
}